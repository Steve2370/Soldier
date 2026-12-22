<?php

namespace Tests\Feature\Audit;

use App\Helpers\SessionHelper;
use App\Mail\CodeMfaMail;
use App\Models\User;
use App\Services\Auth\MfaChallengeService;
use App\Services\Auth\MfaService;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Mockery;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * Connexion zero-knowledge : le site vérifie le mot de passe du COMPTE et le MFA,
 * puis envoie vers /deverrouiller. Le master password n'est jamais envoyé.
 */
class AuthenticationTest extends LegacySchemaAuditTestCase
{
    public function test_account_password_login_leads_to_the_unlock_page_without_any_key(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', [
            'password' => self::PASSWORD,
        ])->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
        self::assertNull(session('zk.preuve'));
        self::assertEmpty(array_filter(array_keys(session()->all()), fn ($k) => str_starts_with($k, 'crypto')));
    }

    public function test_the_master_password_is_refused_if_sent(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', [
            'password' => self::PASSWORD, 'master_password' => self::MASTER,
        ])->assertSessionHasErrors('master_password');
        $this->assertGuest();
    }

    public function test_wrong_account_password_leaves_user_logged_out(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', [
            'password' => 'incorrect-value',
        ])->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    public function test_new_account_can_log_in_with_an_uppercase_email(): void
    {
        [$user] = $this->registeredUser(['email' => 'MixedCase@Example.test']);
        $this->post('/connexion', ['email' => $user->email])->assertRedirect(route('connexion.password'));
        $this->post('/connexion/password', ['password' => self::PASSWORD])->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_password_attempts_stay_limited_when_the_body_carries_another_email(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email]);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/connexion/password', ['password' => "faux-$i", 'email' => "autre-$i@example.test"])->assertSessionHasErrors('password');
        }
        $this->post('/connexion/password', ['password' => self::PASSWORD, 'email' => 'encore@example.test'])->assertStatus(429);
        $this->post('/connexion/password', ['password' => self::PASSWORD, 'email' => ['tableau']])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_slow_password_attempts_are_limited_per_hour(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email]);
        for ($i = 0; $i < 20; $i++) {
            $this->post('/connexion/password', ['password' => "faux-$i"])->assertSessionHasErrors('password');
            $this->travel(61)->seconds();
        }
        $this->post('/connexion/password', ['password' => self::PASSWORD])->assertStatus(429);
        // Une autre adresse IP n'est pas bloquée par la première.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/connexion/password', ['password' => self::PASSWORD])->assertRedirect(route('coffre.deverrouiller'));
    }

    public function test_attempts_spread_over_many_addresses_are_limited_per_account(): void
    {
        [$user] = $this->registeredUser();
        $this->withSession(['login_email' => $user->email]);
        for ($i = 0; $i < 200; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.intdiv($i, 4)])
                ->post('/connexion/password', ['password' => "faux-$i"])->assertSessionHasErrors('password');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/connexion/password', ['password' => self::PASSWORD])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_notification_outage_does_not_break_successful_login(): void
    {
        [$user] = $this->registeredUser();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic provider outage'));
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', [
            'password' => self::PASSWORD,
        ])->assertRedirect(route('coffre.deverrouiller'));
    }

    public function test_email_mfa_requires_valid_code_and_consumes_it(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', [
            'password' => self::PASSWORD,
        ])->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        $this->post('/verification-mfa', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $code = Mail::sent(CodeMfaMail::class)->last()->code;
        $this->post('/verification-mfa', ['code' => $code])->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
        self::assertTrue(SessionHelper::mfaVerifie());
        self::assertNull($user->mfa()->first()->code_hash);
        self::assertNull(SessionHelper::obtenirMfaUserIdPending());
    }

    public function test_mfa_challenge_expires_after_ten_minutes(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD]);
        $code = Mail::sent(CodeMfaMail::class)->last()->code;
        $this->travel(11)->minutes();
        $this->post('/verification-mfa', ['code' => $code])->assertRedirect(route('connexion'));
        $this->assertGuest();
    }

    public function test_totp_is_preferred_over_email_on_the_website(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $user->mfa()->create(['type' => 'totp', 'actif' => true]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD])
            ->assertRedirect(route('mfa.verify'));
        self::assertSame('totp', SessionHelper::typeMfaPending());
        Mail::assertNotSent(CodeMfaMail::class);
    }

    public function test_oauth_login_with_mfa_is_not_authenticated_before_the_code(): void
    {
        [$user] = $this->registeredUser(['oauth_provider' => 'google', 'oauth_id' => 'audit-google']);
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $this->mockGoogle($user->email, 'audit-google');

        $this->get('/auth/google/callback')->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect();
        $this->assertGuest();

        // La page demandée avant la connexion est retrouvée après le déverrouillage.
        $code = Mail::sent(CodeMfaMail::class)->last()->code;
        $this->post('/verification-mfa', ['code' => $code])->assertRedirect(route('coffre.deverrouiller', ['retour' => '/dashboard']));
        $this->assertAuthenticatedAs($user);
    }

    public function test_recovery_code_is_accepted_by_the_mfa_form(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'totp', 'actif' => true]);
        $codes = app(MfaService::class)->genererCodesRecuperation($user);
        app(MfaChallengeService::class)->begin($user);
        $this->post('/verification-mfa', ['code' => $codes[0]])->assertSessionHasNoErrors()->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_mfa_notification_failure_cannot_leave_an_authenticated_session(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic provider outage'));
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD]);
        $this->assertGuest();
    }

    public function test_google_requires_positive_email_verification(): void
    {
        $oauth = (new OAuthUser)->setRaw([])->map([
            'id' => 'google-audit-id', 'email' => 'unverified@example.test', 'name' => 'Unverified',
        ]);
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->once()->andReturn($oauth);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
        $this->get('/auth/google/callback')->assertRedirect(route('connexion'));
        $this->assertGuest();
        self::assertFalse(User::where('email', 'unverified@example.test')->exists());
    }

    public function test_google_does_not_link_an_existing_local_account(): void
    {
        $user = $this->user();
        $this->mockGoogle($user->email, 'google-existing-id');
        $this->get('/auth/google/callback')->assertRedirect(route('connexion'))->assertSessionHasErrors('email');
        self::assertNull($user->fresh()->oauth_provider);
        $this->assertGuest();
    }

    public function test_google_provider_failure_returns_a_handled_error(): void
    {
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andThrow(new \RuntimeException('Synthetic OAuth outage'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
        $this->get('/auth/google/callback')->assertRedirect(route('connexion'))->assertSessionHasErrors('email');
    }

    public function test_login_rate_limit_blocks_the_sixth_attempt(): void
    {
        $this->withSession(['login_email' => 'unknown@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/connexion/password', ['password' => 'wrong'])->assertRedirect();
        }
        $this->post('/connexion/password', ['password' => 'wrong'])->assertStatus(429);
    }

    public function test_logout_forgets_the_vault_proof_and_mfa_state(): void
    {
        $this->unlock($this->user());
        SessionHelper::marquerMfaVerifie();
        SessionHelper::stockerMfaPendante(123, 'email');
        $this->post('/deconnexion')->assertRedirect(route('connexion'));
        $this->assertGuest();
        self::assertNull(session('zk.preuve'));
        self::assertNull(SessionHelper::obtenirMfaUserIdPending());
        self::assertFalse(SessionHelper::mfaVerifie());
    }

    private function mockGoogle(string $email, string $id): void
    {
        $oauth = (new OAuthUser)->setRaw(['email_verified' => true])->map(['id' => $id, 'email' => $email, 'name' => 'Audit']);
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($oauth);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }
}
