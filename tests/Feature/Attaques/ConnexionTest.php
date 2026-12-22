<?php

namespace Tests\Feature\Attaques;

use App\Models\Passkey;
use App\Models\User;
use App\Services\Auth\ExtensionHandoffService;
use App\Services\Auth\TotpSecretStore;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/** Un attaquant qui essaie d'entrer dans un compte, ou d'y rester après un vol. */
#[Group('attaque')]
class ConnexionTest extends LegacySchemaAuditTestCase
{
    private function inscription(array $overrides = []): array
    {
        return [
            'name' => 'Camille Test', 'email' => 'camille@example.test',
            'password' => 'velours-tambour-92-orage', 'password_confirmation' => 'velours-tambour-92-orage',
            ...BrowserClient::account(self::MASTER)['upload'], ...$overrides,
        ];
    }

    public function test_force_brute_du_mot_de_passe_en_changeant_d_adresse_a_chaque_essai(): void
    {
        $user = $this->user();
        $this->withSession(['login_email' => $user->email]);
        for ($i = 0; $i < 12; $i++) {
            $status = $this->post('/connexion/password', ['password' => "essai-$i", 'email' => "leurre-$i@example.test"])->status();
        }
        self::assertSame(429, $status);
        $this->post('/connexion/password', ['password' => self::PASSWORD, 'email' => 'x@example.test'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_force_brute_de_l_api_de_l_extension(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 12; $i++) {
            $status = $this->postJson('/api/v2/auth/login', ['email' => $user->email, 'password' => "essai-$i"])->status();
        }
        self::assertSame(429, $status);
    }

    public function test_force_brute_du_code_mfa(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey(32);
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD])->assertRedirect(route('mfa.verify'));
        for ($i = 0; $i < 12; $i++) {
            $status = $this->post('/verification-mfa', ['code' => str_pad((string) $i, 6, '0', STR_PAD_LEFT)])->status();
        }
        self::assertSame(429, $status);
        $this->assertGuest();
    }

    public function test_code_mfa_vole_puis_rejoue(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey(32);
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);
        $code = app(Google2FA::class)->getCurrentOtp($secret);
        $login = fn () => $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD]);
        $login();
        $this->post('/verification-mfa', ['code' => $code])->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
        $this->post('/deconnexion');
        $login();
        $this->post('/verification-mfa', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_mfa_contourne_en_ouvrant_directement_le_tableau_de_bord(): void
    {
        $user = $this->user();
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal('JBSWY3DPEHPK3PXP')]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD]);
        $this->get('/dashboard')->assertRedirect(route('connexion'));
        $this->getJson('/coffre/donnees')->assertUnauthorized();
    }

    public function test_enumeration_par_les_messages_de_connexion(): void
    {
        $user = $this->user();
        $known = $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => 'faux']);
        $known->assertSessionHasErrors(['password' => 'Mot de passe du compte incorrect.']);
        $this->flushSession();
        $unknown = $this->withSession(['login_email' => 'absent@example.test'])->post('/connexion/password', ['password' => 'faux']);
        self::assertSame($known->status(), $unknown->status());
        $unknown->assertSessionHasErrors(['password' => 'Mot de passe du compte incorrect.']);
    }

    public function test_enumeration_par_le_temps_de_reponse(): void
    {
        // Un compte inconnu doit coûter le même calcul bcrypt qu'un compte réel.
        $hash = new class($this->app) extends HashManager
        {
            public int $checks = 0;

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->checks++;

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::swap($hash);
        $this->withSession(['login_email' => 'absent@example.test'])->post('/connexion/password', ['password' => 'faux']);
        self::assertSame(1, $hash->checks);
        $this->postJson('/api/v2/auth/login', ['email' => 'absent@example.test', 'password' => 'faux'])->assertUnauthorized();
        self::assertSame(2, $hash->checks);
        $this->assertGuest();
    }

    /** @return array<string, array{string}> */
    public static function motsDePasseFaibles(): array
    {
        return [
            'court' => ['Abc123!x'],
            'divulgué' => ['123456789012'],
            'divulgué long' => ['qwertyuiop123'],
            'répétition' => ['aaaaaaaaaaaaaa'],
            'nom du service' => ['soldier2026'],
            'adresse de la personne' => ['camille@example.test'],
            'tronqué par bcrypt' => [str_repeat('phrase-longue-', 7)],
        ];
    }

    #[DataProvider('motsDePasseFaibles')]
    public function test_bourrage_d_identifiants_avec_un_mot_de_passe_connu(string $password): void
    {
        $this->postJson('/inscription', $this->inscription(['password' => $password, 'password_confirmation' => $password]))
            ->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_adresse_d_une_victime_occupee_par_un_compte_jamais_verifie(): void
    {
        $this->postJson('/inscription', $this->inscription(['name' => 'Pirate']))->assertCreated();
        $squatter = User::sole();
        $this->post('/deconnexion');
        $this->travel(25)->hours();
        $this->postJson('/inscription', $this->inscription(['name' => 'Vraie personne']))->assertCreated();
        self::assertSame('Vraie personne', User::sole()->name);
        self::assertNotSame($squatter->id, User::sole()->id);
    }

    public function test_reprise_d_un_compte_verifie_par_une_nouvelle_inscription(): void
    {
        $victim = $this->user(['email' => 'camille@example.test', 'created_at' => now()->subYear()]);
        $this->postJson('/inscription', $this->inscription())->assertJsonValidationErrors('email');
        self::assertTrue(Hash::check(self::PASSWORD, $victim->fresh()->password));
    }

    public function test_inscription_en_se_declarant_administrateur(): void
    {
        $this->postJson('/inscription', $this->inscription(['is_admin' => true, 'email_verified_at' => now()->toDateTimeString(), 'family_granted_at' => now()->toDateTimeString()]));
        $user = User::sole();
        self::assertFalse((bool) $user->is_admin);
        self::assertNull($user->email_verified_at);
        self::assertNull($user->family_granted_at);
    }

    public function test_fixation_de_session(): void
    {
        $user = $this->user();
        $this->withSession(['login_email' => $user->email]);
        $before = session()->getId();
        $this->post('/connexion/password', ['password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($user);
        self::assertNotSame($before, session()->getId());
    }

    /** Session, jeton d'extension et cookie « Se souvenir de moi » volés à la victime. */
    private function vol(User $user): void
    {
        $user->forceFill(['remember_token' => 'jeton-vole'])->save();
        $user->createToken('extension-chrome', ['read:services']);
        DB::table('sessions')->insert(['id' => str_repeat('v', 40), 'user_id' => $user->id, 'ip_address' => '203.0.113.9', 'user_agent' => 'Pirate', 'payload' => '', 'last_activity' => time()]);
    }

    private function assertVolInutile(User $user): void
    {
        $this->assertDatabaseMissing('sessions', ['user_agent' => 'Pirate']);
        self::assertSame(0, $user->tokens()->count(), 'Le jeton volé ouvre encore l’API.');
        self::assertNotSame('jeton-vole', $user->fresh()->remember_token, 'Le cookie volé reconnecte encore le pirate.');
    }

    public function test_acces_vole_apres_deconnexion_de_tous_les_appareils(): void
    {
        [$user] = $this->registeredUser();
        $this->vol($user);
        $this->unlock($user);
        $this->delete('/settings/sessions')->assertRedirect();
        $this->assertVolInutile($user);
    }

    public function test_acces_vole_apres_changement_du_mot_de_passe(): void
    {
        [$user] = $this->registeredUser();
        $this->vol($user);
        $this->unlock($user);
        $this->post('/settings/mot-de-passe/compte', [
            'mot_de_passe_actuel' => self::PASSWORD,
            'nouveau_mot_de_passe' => 'velours-tambour-92-orage', 'nouveau_mot_de_passe_confirmation' => 'velours-tambour-92-orage',
        ])->assertSessionHasNoErrors();
        $this->assertVolInutile($user);
    }

    public function test_session_volee_apres_deconnexion_de_la_victime(): void
    {
        $user = $this->user();
        $this->actingAs($user)->post('/deconnexion');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect(route('connexion'));
    }

    public function test_preuve_du_coffre_gardee_en_vie_plusieurs_jours(): void
    {
        [$user] = $this->registeredUser();
        $this->actingAs($user)->withSession(['zk.preuve' => ['user' => $user->id, 'at' => now()->subDays(2)->timestamp]]);
        $this->getJson('/coffre/cles')->assertStatus(423);
    }

    public function test_cookie_se_souvenir_de_moi_valable_plus_d_un_mois(): void
    {
        $user = $this->user();
        $response = $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD, 'remember' => '1']);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web'));
        if ($cookie !== null) {
            self::assertLessThanOrEqual(now()->addDays(31)->timestamp, $cookie->getExpiresTime());
        } else {
            self::assertLessThanOrEqual(60 * 24 * 31, (int) config('auth.guards.web.remember', 576000));
        }
    }

    public function test_session_ouverte_ajoute_son_propre_second_facteur(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        foreach (['getJson', 'postJson'] as $method) {
            $response = $this->$method('/settings/totp/configurer');
            self::assertNull($response->json('secret'), 'Un secret TOTP est remis sans le master password.');
        }
    }

    public function test_session_ouverte_ajoute_sa_propre_passkey(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        $this->postJson('/passkeys/options-inscription')->assertUnprocessable();
        self::assertNull(session('passkey_challenge'));
    }

    public function test_session_ouverte_desactive_le_mfa_ou_supprime_le_compte(): void
    {
        [$user] = $this->registeredUser();
        $user->mfa()->create(['type' => 'email', 'actif' => true]);
        $this->unlock($user);
        $wrong = BrowserClient::account('un-autre-master-2026')['auth_token'];
        $this->post('/settings/mfa/email/desactiver', ['auth_token' => $wrong]);
        $this->delete('/settings/compte', ['auth_token' => $wrong]);
        self::assertTrue((bool) $user->mfa()->sole()->actif);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'deleted_at' => null]);
    }

    public function test_force_brute_du_mot_de_passe_actuel_dans_les_parametres(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        for ($i = 0; $i < 15; $i++) {
            $status = $this->postJson('/settings/mot-de-passe/compte', ['mot_de_passe_actuel' => "essai-$i",
                'nouveau_mot_de_passe' => 'velours-tambour-92-orage', 'nouveau_mot_de_passe_confirmation' => 'velours-tambour-92-orage'])->status();
        }
        self::assertSame(429, $status);
    }

    public function test_force_brute_du_master_password(): void
    {
        [$user] = $this->registeredUser();
        $this->actingAs($user);
        $wrong = BrowserClient::account('un-autre-master-2026')['auth_token'];
        for ($i = 0; $i < 12; $i++) {
            $status = $this->postJson('/coffre/deverrouiller', ['auth_token' => $wrong])->status();
        }
        self::assertSame(429, $status);
    }

    public function test_code_d_echange_de_l_extension_rejoue(): void
    {
        [$user] = $this->registeredUser();
        $code = app(ExtensionHandoffService::class)->genererCode($user);
        $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])->assertOk();
        self::assertNotSame(200, $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])->status());
    }

    public function test_jeton_expire_ou_sans_le_bon_droit(): void
    {
        [$user] = $this->registeredUser();
        $expired = $user->createToken('t', ['read:services'], now()->subMinute())->plainTextToken;
        $this->withToken($expired)->getJson('/api/v2/vault')->assertUnauthorized();
        $limited = $user->createToken('t', ['vault:unlock'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($limited)->getJson('/api/v2/vault')->assertForbidden();
    }

    public function test_passkey_d_une_autre_personne_supprimee(): void
    {
        $victim = $this->user();
        $key = Passkey::create(['user_id' => $victim->id, 'nom' => 'Clé', 'credential_id' => 'id', 'cle_publique' => '{}']);
        $this->unlock($this->user());
        $this->delete('/passkeys/'.$key->id);
        $this->assertDatabaseHas('passkeys', ['id' => $key->id]);
    }

    public function test_echecs_et_abus_laissent_une_trace(): void
    {
        $user = $this->user();
        $this->withSession(['login_email' => $user->email]);
        for ($i = 0; $i < 12; $i++) {
            $this->post('/connexion/password', ['password' => "essai-$i"]);
        }
        $this->assertDatabaseHas('activity_logs', ['action' => 'connexion_echec', 'user_id' => $user->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'limite_atteinte']);
    }
}
