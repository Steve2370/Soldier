<?php

namespace Tests\Feature\Audit;

use App\Mail\CodeMfaMail;
use App\Mail\NouvelleConnexionMail;
use App\Models\User;
use App\Services\Auth\KnownDeviceService;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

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
