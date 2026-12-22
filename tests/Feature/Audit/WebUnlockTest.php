<?php

namespace Tests\Feature\Audit;

use App\Mail\CodeCoffreAncienMail;
use App\Models\CleUser;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * /deverrouiller : le navigateur prouve le master password par un jeton dérivé ;
 * le serveur ne renvoie le matériel chiffré qu'après cette preuve.
 */
class WebUnlockTest extends LegacySchemaAuditTestCase
{
    public function test_kdf_gives_only_public_parameters(): void
    {
        [$user] = $this->registeredUser();
        $response = $this->actingAs($user)->postJson('/coffre/kdf')->assertOk();
        self::assertSame(['kdf_params', 'kdf_salt', 'nouveau'], collect($response->json())->keys()->sort()->values()->all());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_correct_proof_releases_the_encrypted_material_and_opens_the_session(): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->actingAs($user)->getJson('/coffre/donnees')->assertStatus(423);

        $response = $this->postJson('/coffre/deverrouiller', ['auth_token' => $browser['auth_token'], 'retour' => '/corbeille'])
            ->assertOk()->assertJsonPath('user_id', $user->id)->assertJsonPath('redirect', '/corbeille');
        self::assertEquals($browser['upload']['cles']['encrypted_kek'], $response->json('cles.encrypted_kek'));
        self::assertArrayNotHasKey('master_auth_hash', $response->json('cles'));
        $this->getJson('/coffre/donnees')->assertOk();

        $this->postJson('/coffre/verrouiller')->assertOk();
        $this->getJson('/coffre/donnees')->assertStatus(423);
    }

    public function test_wrong_proof_is_refused_and_rate_limited(): void
    {
        [$user] = $this->registeredUser();
        $wrong = BrowserClient::account('pas-le-bon')['auth_token'];
        $this->actingAs($user);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/coffre/deverrouiller', ['auth_token' => $wrong])
                ->assertUnprocessable()->assertJsonPath('error', 'master_password_incorrect')->assertJsonMissingPath('cles');
        }
        $this->postJson('/coffre/deverrouiller', ['auth_token' => $wrong])->assertStatus(429);
        $this->getJson('/coffre/donnees')->assertStatus(423);
    }

    public function test_master_password_and_malformed_tokens_are_refused(): void
    {
        [$user] = $this->registeredUser();
        $this->actingAs($user)->postJson('/coffre/deverrouiller', ['master_password' => self::MASTER])->assertJsonValidationErrors('auth_token');
        $this->postJson('/coffre/deverrouiller', ['auth_token' => str_repeat('a', 10)])->assertJsonValidationErrors('auth_token');
    }

    public function test_external_return_addresses_are_ignored(): void
    {
        [$user, $browser] = $this->registeredUser();
        foreach (['https://evil.example/x', '//evil.example', '/\\evil.example', '/coffre/donnees'] as $retour) {
            $this->actingAs($user)->postJson('/coffre/deverrouiller', ['auth_token' => $browser['auth_token'], 'retour' => $retour])
                ->assertJsonPath('redirect', route('dashboard'));
        }
    }

    public function test_account_created_before_the_switch_claims_its_first_token_once(): void
    {
        [$user, $browser] = $this->registeredUser();
        CleUser::where('user_id', $user->id)->update(['master_auth_hash' => null]);
        $this->actingAs($user);
        $this->postJson('/coffre/ancien/code')->assertOk();
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertOk();

        $kdf = $this->postJson('/coffre/kdf')->assertOk()->json();
        self::assertArrayHasKey('cles', $kdf, 'Le navigateur vérifie le master password localement avant de déposer son jeton.');
        self::assertEquals($browser['upload']['cles']['verification_master_key'], $kdf['cles']['verification_master_key']);

        $this->postJson('/coffre/deverrouiller', ['auth_token' => $browser['auth_token']])->assertOk();
        self::assertTrue(app(MasterAuthToken::class)->verify($user->clesUser()->sole(), $browser['auth_token']));
        self::assertArrayNotHasKey('cles', $this->postJson('/coffre/kdf')->json());

        // Une fois enregistré, un autre jeton ne peut plus le remplacer.
        $this->postJson('/coffre/deverrouiller', ['auth_token' => BrowserClient::account('autre')['auth_token']])->assertUnprocessable();
        self::assertTrue(app(MasterAuthToken::class)->verify($user->clesUser()->sole(), $browser['auth_token']));
    }

    private function sentCode(): string
    {
        return Mail::sent(CodeCoffreAncienMail::class)->last()->code;
    }

    public function test_account_password_alone_cannot_take_over_an_account_created_before_the_switch(): void
    {
        [$user, $browser] = $this->registeredUser();
        CleUser::where('user_id', $user->id)->update(['master_auth_hash' => null]);
        $forged = base64_encode(random_bytes(32));

        // Seul le mot de passe du compte est connu : ni matériel chiffré, ni enregistrement du jeton.
        $this->actingAs($user)->postJson('/coffre/kdf')->assertOk()
            ->assertExactJson(['nouveau' => false, 'confirmation_requise' => true]);
        $this->postJson('/coffre/deverrouiller', ['auth_token' => $forged])
            ->assertConflict()->assertJsonPath('error', 'confirmation_requise')->assertJsonMissingPath('cles');
        $this->getJson('/coffre/donnees')->assertStatus(423);
        self::assertNull($user->clesUser()->sole()->master_auth_hash);

        // Le propriétaire, lui, reçoit le code et ouvre toujours son coffre.
        $this->postJson('/coffre/ancien/code')->assertOk()->assertExactJson(['envoye' => true]);
        Mail::assertSent(CodeCoffreAncienMail::class, fn ($mail) => $mail->hasTo($user->email));
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertOk();
        $this->postJson('/coffre/deverrouiller', ['auth_token' => $browser['auth_token']])->assertOk();
    }

    public function test_confirmation_code_is_limited_expires_and_is_single_use(): void
    {
        [$user] = $this->registeredUser();
        CleUser::where('user_id', $user->id)->update(['master_auth_hash' => null]);
        $this->actingAs($user);
        $this->postJson('/coffre/ancien/confirmer', ['code' => '123456'])->assertUnprocessable();

        $this->postJson('/coffre/ancien/code')->assertOk();
        $code = $this->sentCode();
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/coffre/ancien/confirmer', ['code' => $wrong])->assertUnprocessable();
        }
        $this->postJson('/coffre/ancien/confirmer', ['code' => $code])->assertUnprocessable();

        $this->travel(2)->minutes();
        $this->postJson('/coffre/ancien/code')->assertOk();
        $this->travel(11)->minutes();
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertUnprocessable();

        $this->postJson('/coffre/ancien/code')->assertOk();
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertOk();
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertUnprocessable();
        // La confirmation elle-même expire.
        $this->travel(11)->minutes();
        $this->postJson('/coffre/kdf')->assertJsonPath('confirmation_requise', true);
    }

    public function test_confirmation_does_not_apply_to_another_account_or_to_a_registered_one(): void
    {
        [$first] = $this->registeredUser();
        [$second] = $this->registeredUser();
        CleUser::query()->update(['master_auth_hash' => null]);
        $this->actingAs($first)->postJson('/coffre/ancien/code')->assertOk();
        $this->postJson('/coffre/ancien/confirmer', ['code' => $this->sentCode()])->assertOk();
        $this->actingAs($second)->postJson('/coffre/kdf')->assertJsonPath('confirmation_requise', true);

        [$recent] = $this->registeredUser();
        $this->actingAs($recent)->postJson('/coffre/ancien/code')->assertConflict();
    }

    public function test_mail_outage_is_reported_and_does_not_confirm_anything(): void
    {
        [$user] = $this->registeredUser();
        CleUser::where('user_id', $user->id)->update(['master_auth_hash' => null]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic provider outage'));
        $this->actingAs($user)->postJson('/coffre/ancien/code')->assertStatus(503)->assertJsonPath('error', 'courriel_indisponible');
        $this->postJson('/coffre/kdf')->assertJsonPath('confirmation_requise', true);
    }

    public function test_unlock_requires_a_logged_in_account(): void
    {
        $this->postJson('/coffre/kdf')->assertUnauthorized();
        $this->postJson('/coffre/deverrouiller', ['auth_token' => str_repeat('A', 43).'='])->assertUnauthorized();
        $this->get('/deverrouiller')->assertRedirect(route('connexion'));
    }
}
