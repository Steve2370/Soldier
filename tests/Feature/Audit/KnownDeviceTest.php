<?php

namespace Tests\Feature\Audit;

use App\Mail\CodeMfaMail;
use App\Mail\NouvelleConnexionMail;
use App\Models\Passkey;
use App\Models\User;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\PasskeyService;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\Two\User as OAuthUser;
use Mockery;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/** L'alerte « Nouvelle connexion » ne part que pour un appareil encore inconnu du compte. */
class KnownDeviceTest extends LegacySchemaAuditTestCase
{
    public function test_alert_is_sent_once_per_device(): void
    {
        [$user] = $this->registeredUser();

        $this->keepDeviceCookie($this->login($user), $user);
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        // Même navigateur, même après déconnexion, changement de réseau et mise à jour.
        $this->logout();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Navigateur mis à jour']);
        $this->login($user)->assertCookie($this->cookie($user));
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        // Autre appareil : même adresse IP et même user-agent, mais pas de cookie.
        $this->logout();
        $this->forgetCookies();
        $this->login($user);
        Mail::assertSent(NouvelleConnexionMail::class, 2);
    }

    public function test_device_cookie_is_persistent_and_protected(): void
    {
        config(['session.secure' => true]);
        [$user] = $this->registeredUser();

        $cookie = $this->login($user)->getCookie($this->cookie($user), false);

        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertGreaterThan(now()->addDays(399)->timestamp, $cookie->getExpiresTime());
    }

    public function test_device_known_for_one_account_is_new_for_another(): void
    {
        [$first] = $this->registeredUser();
        [$second] = $this->registeredUser();
        $response = $this->login($first);
        $this->keepDeviceCookie($response, $first);
        // Valeur du premier compte recopiée sous le nom du second.
        $this->withCookie($this->cookie($second), $response->getCookie($this->cookie($first))->getValue());
        $this->logout();

        $this->login($second);

        Mail::assertSent(NouvelleConnexionMail::class, fn ($mail) => $mail->user->is($second));
    }

    public function test_forged_cookie_does_not_silence_the_alert(): void
    {
        [$user] = $this->registeredUser();
        $this->withUnencryptedCookie($this->cookie($user), 'valeur-inventee');

        $this->login($user);

        Mail::assertSent(NouvelleConnexionMail::class, 1);
    }

    public function test_mfa_login_alerts_only_for_a_new_device(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);

        // Mot de passe seul : ni alerte ni appareil reconnu avant le second facteur.
        $this->login($user, 'mfa.verify')->assertCookieMissing($this->cookie($user));
        Mail::assertNotSent(NouvelleConnexionMail::class);
        $this->keepDeviceCookie($this->submitMfaCode(), $user);
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        $this->logout();
        $this->login($user, 'mfa.verify');
        $this->submitMfaCode();
        Mail::assertSent(NouvelleConnexionMail::class, 1);
    }

    public function test_registration_device_is_known(): void
    {
        $response = $this->postJson('/inscription', [
            'name' => 'Audit User', 'email' => 'appareil@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ...BrowserClient::account(self::MASTER)['upload'],
        ])->assertCreated();
        $user = User::where('email', 'appareil@example.test')->firstOrFail();
        $this->keepDeviceCookie($response, $user);
        $this->logout();

        $this->login($user);

        Mail::assertNotSent(NouvelleConnexionMail::class);
    }

    public function test_password_change_forgets_the_other_devices_only(): void
    {
        [$user] = $this->registeredUser();
        $old = $this->login($user)->getCookie($this->cookie($user))->getValue();
        $this->withCookie($this->cookie($user), $old);
        $this->keepDeviceCookie($this->changePassword(), $user);
        $user->refresh();

        $this->logout();
        $this->login($user, password: 'replacement-password');
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        // Un autre appareil, resté avec l'ancien cookie, redevient inconnu.
        $this->logout();
        $this->withCookie($this->cookie($user), $old);
        $this->login($user, password: 'replacement-password');
        Mail::assertSent(NouvelleConnexionMail::class, 2);
    }

    public function test_password_change_does_not_trust_an_unknown_device(): void
    {
        [$user] = $this->registeredUser();
        $this->login($user);

        // Session ouverte ailleurs, sans cookie d'appareil.
        $this->changePassword()->assertCookieMissing($this->cookie($user));
    }

    public function test_device_stays_unknown_when_the_alert_could_not_be_sent(): void
    {
        [$user] = $this->registeredUser();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic provider outage'));

        $this->login($user)->assertCookieMissing($this->cookie($user));
    }

    public function test_login_without_user_agent_still_alerts(): void
    {
        [$user] = $this->registeredUser();
        $this->withServerVariables(['HTTP_USER_AGENT' => null]);

        $this->login($user);

        Mail::assertSent(NouvelleConnexionMail::class, fn ($mail) => $mail->appareil === 'Appareil inconnu');
    }

    #[DataProvider('oauthProviders')]
    public function test_oauth_login_alerts_only_for_a_new_device(string $provider): void
    {
        [$user] = $this->registeredUser(['oauth_provider' => $provider, 'oauth_id' => 'audit-oauth']);

        $this->keepDeviceCookie($this->oauthLogin($provider, $user->email), $user);
        Mail::assertSent(NouvelleConnexionMail::class, fn ($mail) => $mail->user->is($user));

        $this->logout();
        $this->oauthLogin($provider, $user->email);
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        $this->logout();
        $this->forgetCookies();
        $this->oauthLogin($provider, $user->email);
        Mail::assertSent(NouvelleConnexionMail::class, 2);
    }

    public static function oauthProviders(): array
    {
        return ['Google' => ['google'], 'GitHub' => ['github']];
    }

    public function test_oauth_login_with_mfa_alerts_after_the_code(): void
    {
        [$user] = $this->registeredUser(['oauth_provider' => 'google', 'oauth_id' => 'audit-oauth']);
        $user->mfa()->create(['type' => 'email', 'actif' => true]);

        $this->oauthLogin('google', $user->email, 'mfa.verify')->assertCookieMissing($this->cookie($user));
        Mail::assertNotSent(NouvelleConnexionMail::class);

        $this->submitMfaCode()->assertCookie($this->cookie($user));
        Mail::assertSent(NouvelleConnexionMail::class, 1);
    }

    public function test_account_created_with_oauth_knows_its_device(): void
    {
        $response = $this->oauthLogin('google', 'nouveau@example.test');
        $this->keepDeviceCookie($response, User::where('email', 'nouveau@example.test')->firstOrFail());

        $this->logout();
        $this->oauthLogin('google', 'nouveau@example.test');

        Mail::assertNotSent(NouvelleConnexionMail::class);
    }

    public function test_passkey_login_alerts_only_for_a_new_device(): void
    {
        [$user] = $this->registeredUser();
        $key = $this->passkey($user);

        $this->keepDeviceCookie($this->passkeyLogin($key, $user), $user);
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        $this->logout();
        $this->passkeyLogin($key, $user);
        Mail::assertSent(NouvelleConnexionMail::class, 1);

        $this->logout();
        $this->forgetCookies();
        $this->passkeyLogin($key, $user);
        Mail::assertSent(NouvelleConnexionMail::class, 2);
    }

    /** Les tests partagent une seule application : sans cela, un cookie mis en file repartirait à chaque réponse. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        Cookie::flushQueuedCookies();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function login(User $user, string $destination = 'coffre.deverrouiller', string $password = self::PASSWORD): TestResponse
    {
        return $this->withSession(['login_email' => $user->email])
            ->post('/connexion/password', ['password' => $password])
            ->assertRedirect(route($destination));
    }

    private function oauthLogin(string $provider, string $email, string $destination = 'coffre.deverrouiller'): TestResponse
    {
        $profile = (new OAuthUser)->setRaw(['email_verified' => true])->map(['id' => 'audit-oauth', 'email' => $email, 'name' => 'Audit']);
        Socialite::shouldReceive('driver')->with($provider)->andReturn(Mockery::mock(['user' => $profile]));

        return $this->get("/auth/$provider/callback")->assertRedirect(route($destination));
    }

    /** Vraie clé P-256 : la signature est vérifiée par le serveur comme en production. */
    private function passkey(User $user): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $point = openssl_pkey_get_details($key)['ec'];
        $cose = hex2bin('a5010203262001215820').str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            .hex2bin('225820').str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $record = CredentialRecord::create('audit-passkey', 'public-key', [], 'none', EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'), $cose, (string) $user->id, 0);
        Passkey::create([
            'user_id' => $user->id, 'nom' => 'Audit', 'credential_id' => Base64UrlSafe::encodeUnpadded('audit-passkey'),
            'cle_publique' => app(PasskeyService::class)->serialiserSource($record),
        ]);

        return $key;
    }

    private function passkeyLogin(\OpenSSLAsymmetricKey $key, User $user): TestResponse
    {
        $options = $this->postJson('/passkeys/options-connexion')->assertOk();
        $client = json_encode([
            'type' => 'webauthn.get', 'challenge' => $options->json('challenge'), 'origin' => config('app.url'),
        ], JSON_UNESCAPED_SLASHES);
        // Présence et vérification de l'utilisateur (0x05), compteur à zéro.
        $data = hash('sha256', $options->json('rpId'), true)."\x05".pack('N', 0);
        openssl_sign($data.hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);
        $id = Base64UrlSafe::encodeUnpadded('audit-passkey');

        return $this->withCredentials()->postJson('/passkeys/connecter', ['credential' => [
            'id' => $id, 'rawId' => $id, 'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($data),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded((string) $user->id),
            ],
        ]])->assertOk()->assertJson(['redirect' => route('coffre.deverrouiller')]);
    }

    private function submitMfaCode(): TestResponse
    {
        return $this->post('/verification-mfa', ['code' => Mail::sent(CodeMfaMail::class)->last()->code])
            ->assertRedirect(route('coffre.deverrouiller'));
    }

    private function changePassword(): TestResponse
    {
        return $this->withSession(['zk.preuve' => ['user' => auth()->id(), 'at' => now()->timestamp]])
            ->post('/settings/mot-de-passe/compte', [
                'mot_de_passe_actuel' => self::PASSWORD, 'nouveau_mot_de_passe' => 'replacement-password',
                'nouveau_mot_de_passe_confirmation' => 'replacement-password',
            ])->assertRedirect(route('settings'));
    }

    private function logout(): void
    {
        $this->post('/deconnexion')->assertRedirect(route('connexion'));
        $this->assertGuest();
    }

    /** Le client de test, contrairement à un navigateur, ne garde pas les cookies reçus. */
    private function keepDeviceCookie(TestResponse $response, User $user): void
    {
        $response->assertCookie($this->cookie($user));
        $this->withCookie($this->cookie($user), $response->getCookie($this->cookie($user))->getValue());
    }

    private function forgetCookies(): void
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }

    private function cookie(User $user): string
    {
        return app(KnownDeviceService::class)->cookieName($user);
    }
}
