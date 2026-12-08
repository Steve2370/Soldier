<?php

namespace Tests\Feature\Audit;

use App\Exceptions\InvalidMasterPasswordException;
use App\Helpers\SessionHelper;
use App\Mail\CodeMfaMail;
use App\Services\Auth\MfaService;
use App\Services\Auth\TotpSecretStore;
use App\Services\Coffre\CleManagementService;
use App\Services\Coffre\CoffreService;
use App\Services\Crypto\AesEncryptionService;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

class SettingsAndMfaTest extends LegacySchemaAuditTestCase
{
    /** Ce que calcule le navigateur (changeMasterPassword) : nouvelle KEK, mêmes clé privée et clés de coffre. */
    private function rotation(array $browser, string $newMaster): array
    {
        $next = BrowserClient::account($newMaster);
        $aes = app(AesEncryptionService::class);
        $cles = $next['upload']['cles'];
        $cles['encrypted_private_key'] = $aes->encrypt($browser['private_key'], $next['kek']);
        unset($cles['public_key']);

        return ['cles' => $cles, 'kek' => $next['kek'], 'auth_token' => $next['auth_token']];
    }

    public function test_master_password_rotation_happens_in_the_browser_and_preserves_everything(): void
    {
        [$user, $browser] = $this->registeredUser();
        $vault = $user->coffres()->sole();
        $element = $this->element($vault, $browser['data_key']);
        $user->createToken('extension-chrome', ['read:services']);
        $this->unlock($user);

        $material = $this->getJson('/coffre/cles')->assertOk()->json();
        self::assertSame([$vault->id], array_column($material['coffres'], 'id'));
        $new = $this->rotation($browser, '  new master with spaces  ');
        $body = [
            'auth_token' => $browser['auth_token'], 'nouveau_auth_token' => $new['auth_token'], 'cles' => $new['cles'],
            'coffres' => [['id' => $vault->id, 'data_key_encrypted' => app(AesEncryptionService::class)->encrypt($browser['data_key'], $new['kek'])]],
        ];

        // Sans preuve de l'ancien, ou avec un coffre oublié : refusé, rien ne change.
        $this->postJson('/settings/mot-de-passe', [...$body, 'auth_token' => $new['auth_token']])->assertUnprocessable();
        $this->postJson('/settings/mot-de-passe', [...$body, 'coffres' => []])->assertJsonValidationErrors('coffres');
        $this->postJson('/settings/mot-de-passe', [...$body, 'ancien_master_password' => self::MASTER])->assertJsonValidationErrors('ancien_master_password');
        self::assertTrue(app(MasterAuthToken::class)->verify($user->clesUser()->sole(), $browser['auth_token']));

        $this->postJson('/settings/mot-de-passe', $body)->assertOk()->assertJsonPath('redirect', route('settings'));
        $keys = $user->clesUser()->sole();
        self::assertTrue(app(MasterAuthToken::class)->verify($keys, $new['auth_token']));
        self::assertFalse(app(MasterAuthToken::class)->verify($keys, $browser['auth_token']));
        $unlocked = app(CleManagementService::class)->deverouillerCles($user->fresh(), '  new master with spaces  ');
        self::assertSame($browser['private_key'], $unlocked['cle_privee']);
        $dataKey = app(CleManagementService::class)->dechiffrerDataKeyCoffre($vault->fresh()->data_key_encrypted, $unlocked['kek']);
        self::assertSame('vault-secret-value', app(CoffreService::class)->lireElement($element, $dataKey)['donnees']['mot_de_passe']);
        self::assertSame(0, $user->tokens()->count(), 'Les sessions de l’extension doivent se rouvrir.');
        $this->expectException(InvalidMasterPasswordException::class);
        app(CleManagementService::class)->deverouillerCles($user->fresh(), self::MASTER);
    }

    public function test_disabling_mfa_requires_the_master_password_proof_not_the_password(): void
    {
        [$user, $browser] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $this->unlock($user);
        $this->post('/settings/mfa/email/desactiver', ['master_password' => self::MASTER])->assertSessionHasErrors();
        $this->post('/settings/mfa/email/desactiver', ['auth_token' => BrowserClient::account('autre')['auth_token']])->assertSessionHasErrors('master_password');
        self::assertTrue($user->mfa()->sole()->actif);
        $this->post('/settings/mfa/email/desactiver', ['auth_token' => $browser['auth_token']])->assertSessionHasNoErrors();
        self::assertFalse((bool) $user->mfa()->sole()->actif);
    }

    public function test_account_password_change_requires_current_password(): void
    {
        $user = $this->user();
        $this->unlock($user, random_bytes(32));
        $this->post('/settings/mot-de-passe/compte', [
            'mot_de_passe_actuel' => 'wrong', 'nouveau_mot_de_passe' => 'replacement-password',
            'nouveau_mot_de_passe_confirmation' => 'replacement-password',
        ])->assertSessionHasErrors('mot_de_passe_actuel');
        self::assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->post('/settings/mot-de-passe/compte', [
            'mot_de_passe_actuel' => self::PASSWORD, 'nouveau_mot_de_passe' => 'replacement-password',
            'nouveau_mot_de_passe_confirmation' => 'replacement-password',
        ])->assertRedirect(route('settings'));
        self::assertTrue(Hash::check('replacement-password', $user->fresh()->password));
    }

    public function test_avatar_upload_replacement_and_removal(): void
    {
        Storage::fake('public');
        $user = $this->user();
        $this->unlock($user, random_bytes(32));
        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('avatar.png')])->assertRedirect();
        $oldPath = $user->fresh()->avatar;
        Storage::disk('public')->assertExists($oldPath);
        $this->post('/settings/avatar', ['avatar' => UploadedFile::fake()->image('new.png')])->assertRedirect();
        Storage::disk('public')->assertMissing($oldPath);
        $newPath = $user->fresh()->avatar;
        Storage::disk('public')->assertExists($newPath);
        $this->delete('/settings/avatar')->assertRedirect();
        Storage::disk('public')->assertMissing($newPath);
        self::assertNull($user->fresh()->avatar);
    }

    public function test_avatar_rejects_non_images(): void
    {
        Storage::fake('public');
        $this->unlock($this->user(), random_bytes(32));
        $this->postJson('/settings/avatar', ['avatar' => UploadedFile::fake()->create('payload.php', 1, 'application/x-php')])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
        self::assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_session_revocation_is_scoped_to_current_user(): void
    {
        $user = $this->user();
        $other = $this->user();
        foreach (['own-session' => $user, 'foreign-session' => $other] as $id => $owner) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }
        $this->unlock($user, random_bytes(32));
        $this->delete('/settings/sessions/foreign-session')->assertRedirect();
        $this->assertDatabaseHas('sessions', ['id' => 'foreign-session']);
        $this->delete('/settings/sessions/own-session')->assertRedirect();
        $this->assertDatabaseMissing('sessions', ['id' => 'own-session']);
    }

    public function test_email_mfa_code_is_hashed_single_use_and_expires(): void
    {
        $user = $this->user();
        $service = app(MfaService::class);
        $service->envoyerCodeEmail($user);
        $code = Mail::sent(CodeMfaMail::class)->sole()->code;
        self::assertNotSame($code, $user->mfa()->sole()->code_hash);
        self::assertTrue($service->verifierCode($user, $code));
        self::assertFalse($service->verifierCode($user, $code));
        $service->envoyerCodeEmail($user);
        $code = Mail::sent(CodeMfaMail::class)->last()->code;
        $this->travel(11)->minutes();
        self::assertFalse($service->verifierCode($user, $code));
    }

    public function test_email_mfa_locks_after_five_wrong_codes(): void
    {
        $user = $this->user();
        $service = app(MfaService::class);
        $service->envoyerCodeEmail($user);
        $code = Mail::sent(CodeMfaMail::class)->sole()->code;
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($service->verifierCode($user, $wrong));
        }
        self::assertFalse($service->verifierCode($user, $code));
    }

    public function test_totp_setup_validate_and_verify_with_pending_keys(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        $response = $this->getJson('/settings/totp/configurer')->assertOk()->assertJsonStructure(['secret', 'otpauth_url']);
        $secret = $response->json('secret');
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $this->post('/settings/totp/valider', ['code' => $code])->assertRedirect(route('settings'));
        $record = $user->mfa()->where('type', 'totp')->sole();
        self::assertTrue($record->actif);
        self::assertNull($record->totp_secret_chiffre, 'Le secret TOTP ne dépend plus de la KEK.');
        self::assertNotNull($record->totp_secret_serveur);
        self::assertStringNotContainsString($secret, $record->totp_secret_serveur);
        self::assertSame($secret, app(TotpSecretStore::class)->reveal($record));
        self::assertCount(8, $record->codes_recuperation);
        SessionHelper::stockerMfaPendante($user->id, 'totp');
        self::assertFalse(app(MfaService::class)->verifierCode($user, $code), 'The setup code was already consumed.');
        $nextCode = app(Google2FA::class)->oathTotp($secret, $record->last_totp_step + 1);
        self::assertTrue(app(MfaService::class)->verifierCode($user, $nextCode));
    }

    public function test_totp_cannot_be_replayed_after_success(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);
        SessionHelper::stockerMfaPendante($user->id, 'totp');
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        self::assertTrue(app(MfaService::class)->verifierCode($user, $code));
        self::assertFalse(app(MfaService::class)->verifierCode($user, $code));
    }

    public function test_server_sealed_totp_secret_verifies_without_any_vault_key(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->mfa()->create([
            'type' => 'totp', 'actif' => true,
            'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret),
        ]);
        SessionHelper::effacer();
        session(['auth.mfa_type' => 'totp']);
        self::assertTrue(app(MfaService::class)->verifierCode($user, app(Google2FA::class)->getCurrentOtp($secret)));
    }

    public function test_legacy_totp_secret_without_kek_is_refused_not_crashing(): void
    {
        $user = $this->user();
        $user->mfa()->create([
            'type' => 'totp', 'actif' => true,
            'totp_secret_chiffre' => json_encode(app(AesEncryptionService::class)->encrypt('JBSWY3DPEHPK3PXP', random_bytes(32))),
        ]);
        SessionHelper::effacer();
        session(['auth.mfa_type' => 'totp']);
        self::assertFalse(app(MfaService::class)->verifierCode($user, '123456'));
    }

    public function test_account_deletion_requires_password_and_removes_keys_and_tokens(): void
    {
        [$user] = $this->registeredUser();
        $user->createToken('audit');
        $this->unlock($user);
        $this->delete('/settings/compte', ['password_confirmation' => 'wrong'])->assertSessionHasErrors('password_confirmation');
        $this->assertDatabaseCount('cles_user', 1);
        $this->delete('/settings/compte', ['password_confirmation' => self::PASSWORD])->assertRedirect(route('welcome'));
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseCount('cles_user', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertGuest();
    }
}
