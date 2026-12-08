<?php

namespace Tests\Feature\Audit;

use App\Mail\CodeMfaMail;
use App\Models\ElementCoffre;
use App\Models\PartageElement;
use App\Services\Auth\ExtensionHandoffService;
use App\Services\Auth\TotpSecretStore;
use App\Services\Coffre\CleManagementService;
use App\Services\Crypto\Argon2CleDerivation;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * API v2 : le master password ne transite jamais ; les données chiffrées ne sont
 * remises qu'après la preuve dérivée du master password (MasterAuthToken).
 */
class ApiV2ZeroKnowledgeTest extends LegacySchemaAuditTestCase
{
    private function proof($user, string $master = self::MASTER): string
    {
        $keys = $user->clesUser()->sole();
        $masterKey = app(Argon2CleDerivation::class)->recalculer($master, $keys->kdf_salt, $keys->kdf_params);

        return app(MasterAuthToken::class)->fromMasterKey($masterKey);
    }

    private function login($user): string
    {
        return $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()->json('token');
    }

    public function test_password_login_returns_only_what_is_needed_to_derive_the_key(): void
    {
        [$user] = $this->registeredUser();
        $response = $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('etape', 'deverrouillage')
            ->assertJsonPath('kdf.sel', $user->clesUser->kdf_salt);

        $body = json_encode($response->json());
        foreach (['encrypted_kek', 'verification', 'encrypted_private_key', 'data_key_encrypted', 'payload_encrypted'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
        self::assertSame(['vault:unlock'], $user->tokens()->sole()->abilities);
        self::assertNotNull($user->tokens()->sole()->expires_at);
    }

    public function test_unlock_token_cannot_read_the_vault(): void
    {
        [$user] = $this->registeredUser();
        $token = $this->login($user);
        $this->withToken($token)->getJson('/api/v2/vault')->assertForbidden();
        $this->withToken($token)->getJson('/api/services')->assertStatus(410);
        $this->withToken($token)->getJson('/api/auth/oauth-data')->assertStatus(410);
    }

    public function test_master_password_is_never_accepted_nor_needed(): void
    {
        [$user] = $this->registeredUser();
        $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => 'wrong', 'master_password' => self::MASTER])
            ->assertUnauthorized();
    }

    public function test_wrong_password_and_unknown_account_look_identical(): void
    {
        [$user] = $this->registeredUser();
        $wrong = $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized()->json();
        $unknown = $this->postJson('/api/v2/auth/login', ['email' => 'absent@example.test', 'password' => 'wrong'])->assertUnauthorized()->json();
        self::assertSame($wrong, $unknown);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_oauth_accounts_cannot_use_password_login(): void
    {
        [$user] = $this->registeredUser(['oauth_provider' => 'google', 'oauth_id' => 'g-1']);
        $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertUnauthorized();
    }

    public function test_unverified_email_is_refused(): void
    {
        [$user] = $this->registeredUser(['email_verified_at' => null]);
        $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertForbidden();
    }

    public function test_proof_of_master_password_releases_encrypted_material_and_burns_the_unlock_token(): void
    {
        [$user] = $this->registeredUser();
        $token = $this->login($user);

        $this->withToken($token)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user, 'pas-le-bon-master')])
            ->assertUnauthorized();

        $response = $this->withToken($token)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])
            ->assertOk()->assertJsonPath('etape', 'pret')
            ->assertJsonStructure(['token', 'cles' => ['kdf_salt', 'kdf_params', 'encrypted_kek', 'encrypted_private_key', 'verification_master_key', 'public_key']]);

        self::assertSame(['read:services'], $user->tokens()->sole()->abilities, 'Le jeton de déverrouillage est consommé.');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($response->json('token'))->getJson('/api/v2/vault')->assertOk();
    }

    public function test_account_without_auth_hash_is_asked_to_sign_in_on_the_website_first(): void
    {
        [$user] = $this->registeredUser();
        $user->clesUser()->update(['master_auth_hash' => null]);
        $this->withToken($this->login($user))->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])
            ->assertStatus(409)->assertJsonPath('error', 'auth_hash_missing');
    }

    public function test_email_mfa_is_required_before_unlock(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);

        $mfaToken = $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(428)->assertJsonPath('mfa_type', 'email')->json('token');
        $this->withToken($mfaToken)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])->assertForbidden();

        $code = Mail::sent(CodeMfaMail::class)->sole()->code;
        $this->app['auth']->forgetGuards();
        $unlockToken = $this->withToken($mfaToken)->postJson('/api/v2/auth/mfa', ['code' => $code])
            ->assertOk()->assertJsonPath('etape', 'deverrouillage')->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($unlockToken)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])->assertOk();
    }

    public function test_totp_is_preferred_over_email_when_both_are_active(): void
    {
        [$user] = $this->registeredUser();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);

        $mfaToken = $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(428)->assertJsonPath('mfa_type', 'totp')->json('token');
        Mail::assertNothingSent();

        $this->withToken($mfaToken)->postJson('/api/v2/auth/mfa', ['code' => '000000'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->withToken($mfaToken)->postJson('/api/v2/auth/mfa', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertOk();
    }

    public function test_google_handoff_code_gives_an_unlock_token_not_vault_access(): void
    {
        [$user] = $this->registeredUser();
        $code = app(ExtensionHandoffService::class)->genererCode($user);
        $token = $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])
            ->assertOk()->assertJsonPath('etape', 'deverrouillage')->json('token');
        $this->withToken($token)->getJson('/api/v2/vault')->assertForbidden();
        $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])->assertUnprocessable();
    }

    public function test_vault_returns_v1_and_v2_items_and_only_selected_shares(): void
    {
        [$owner, $ownerKeys] = $this->registeredUser();
        [$recipient] = $this->registeredUser();
        $vault = $owner->coffres()->sole();
        $key = app(CleManagementService::class)->dechiffrerDataKeyCoffre($vault->data_key_encrypted, $ownerKeys['kek']);
        $v1 = $this->element($vault, $key, ['label' => 'Ancien format']);
        $v2 = ElementCoffre::create([
            'coffre_id' => $vault->id, 'type' => 'login', 'label' => '', 'url' => null,
            'payload_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB==', 'iv' => '', 'auth_tag' => '',
            'version_schema' => 2, 'uuid' => (string) Str::uuid(), 'item_key_encrypted' => '2.CCCCCCCCCCCCCCCC.DDDDDDDDDDDDDDDDDDDDDD==',
        ]);
        $hidden = ElementCoffre::create([
            'coffre_id' => $vault->id, 'type' => 'note', 'label' => '', 'payload_encrypted' => 'x', 'iv' => '', 'auth_tag' => '',
            'version_schema' => 2, 'uuid' => (string) Str::uuid(), 'item_key_encrypted' => 'y',
        ]);
        PartageElement::create([
            'element_id' => $v2->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $recipient->id,
            'item_key_encrypted' => 'rsa-wrapped-item-key', 'permission' => 'lecture',
        ]);
        PartageElement::create([
            'element_id' => $hidden->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $recipient->id,
            'item_key_encrypted' => 'expired', 'permission' => 'lecture', 'expire_le' => now()->subMinute(),
        ]);

        $own = $this->withToken($owner->createToken('t', ['read:services'])->plainTextToken)->getJson('/api/v2/vault')->assertOk()->json();
        self::assertCount(3, $own['elements']);
        $byId = collect($own['elements'])->keyBy('id');
        self::assertSame('Ancien format', $byId[$v1->id]['label'], 'Un élément v1 garde son nom en clair jusqu’à sa migration.');
        self::assertNull($byId[$v2->id]['label']);
        self::assertSame($v2->uuid, $byId[$v2->id]['uuid']);
        self::assertSame('kek', $own['coffres'][0]['data_key_type']);

        $this->app['auth']->forgetGuards();
        $shared = $this->withToken($recipient->createToken('t', ['read:services'])->plainTextToken)->getJson('/api/v2/vault')->assertOk()->json();
        self::assertCount(1, $shared['partages_elements'], 'Le partage expiré n’apparaît pas.');
        self::assertSame($v2->id, $shared['partages_elements'][0]['element']['id']);
        self::assertSame('rsa-wrapped-item-key', $shared['partages_elements'][0]['item_key_encrypted']);
        self::assertNotContains($owner->coffres()->sole()->id, collect($shared['coffres'])->pluck('id')->all(),
            'Un partage par élément ne donne jamais la clé du coffre.');
    }

    public function test_unlock_attempts_are_rate_limited(): void
    {
        [$user] = $this->registeredUser();
        $token = $this->login($user);
        $wrong = $this->proof($user, 'faux');
        for ($i = 0; $i < 5; $i++) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->postJson('/api/v2/vault/unlock', ['auth_token' => $wrong])->assertUnauthorized();
        }
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v2/vault/unlock', ['auth_token' => $this->proof($user)])->assertTooManyRequests();
    }
}
