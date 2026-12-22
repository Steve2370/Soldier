<?php

namespace Tests\Feature\Attaques;

use App\Mail\MotDePasseChangeMail;
use App\Mail\MotDePasseOublieMail;
use App\Models\User;
use App\Services\Auth\AccountPasswordReset;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\TotpSecretStore;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Group;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\LegacySchemaAuditTestCase;

/** Le mot de passe oublié : pour la personne qui l'a perdu, et contre celle qui voudrait s'en servir. */
#[Group('attaque')]
class MotDePasseOublieTest extends LegacySchemaAuditTestCase
{
    private const string NOUVEAU = 'velours-tambour-92-orage';

    private function demander(string $email): void
    {
        $this->post('/mot-de-passe/oublie', ['email' => $email])
            ->assertRedirect(route('mot-de-passe.oublie'))->assertSessionHasNoErrors()->assertSessionHas('lien_demande', $email);
    }

    /** Adresse du lien contenu dans le dernier courriel. */
    private function lien(User $user): string
    {
        $url = Mail::sent(MotDePasseOublieMail::class, fn ($mail) => $mail->hasTo($user->email))->last()?->url;
        self::assertIsString($url);

        return $url;
    }

    private function choisir(string $password = self::NOUVEAU, ?string $confirmation = null)
    {
        return $this->post('/mot-de-passe/nouveau', ['nouveau_mot_de_passe' => $password, 'nouveau_mot_de_passe_confirmation' => $confirmation ?? $password]);
    }

    public function test_reinitialisation_complete_sans_toucher_au_coffre(): void
    {
        [$user] = $this->registeredUser();
        $keys = $user->clesUser->getAttributes();
        $vaults = $user->coffres()->get()->toArray();
        $this->get('/mot-de-passe/oublie')->assertOk();
        $this->demander(strtoupper($user->email));
        $this->get('/mot-de-passe/oublie')->assertOk()->assertSee('Vérifiez vos courriels');

        $this->get($this->lien($user))->assertRedirect(route('mot-de-passe.nouveau'));
        $this->get('/mot-de-passe/nouveau')->assertOk()->assertSee($user->email);
        $this->withHeader('User-Agent', 'Navigateur audit')->withSession(['reste' => 'avant']);
        $this->choisir()->assertRedirect(route('connexion.password'))->assertSessionHasNoErrors()->assertSessionMissing('reste');
        $this->assertGuest();

        self::assertTrue(Hash::check(self::NOUVEAU, $user->fresh()->password));
        self::assertSame($keys, $user->fresh()->clesUser->getAttributes());
        self::assertSame($vaults, $user->coffres()->get()->toArray());
        Mail::assertSent(MotDePasseChangeMail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->appareil === 'Navigateur audit');
        $this->assertDatabaseHas('activity_logs', ['user_id' => $user->id, 'action' => 'mot_de_passe_oublie', 'description' => 'Lien de réinitialisation envoyé']);
        $this->assertDatabaseHas('activity_logs', ['user_id' => $user->id, 'action' => 'mot_de_passe_reinitialise']);

        // L'adresse est déjà remplie : il ne reste que le nouveau mot de passe.
        $this->post('/connexion/password', ['password' => self::NOUVEAU])->assertRedirect(route('coffre.deverrouiller'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_mot_de_passe_oublie_ne_contourne_pas_le_second_facteur(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey(32);
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);
        $this->demander($user->email);
        $this->get($this->lien($user));
        $this->choisir()->assertRedirect(route('connexion.password'));
        $this->assertGuest();
        $this->get('/deverrouiller')->assertRedirect(route('connexion'));
        self::assertTrue((bool) $user->mfa()->where('type', 'totp')->sole()->actif);

        $this->post('/connexion/password', ['password' => self::NOUVEAU])->assertRedirect(route('mfa.verify'));
        $this->assertGuest();
        $this->post('/verification-mfa', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_lien_de_reinitialisation_rejoue_ou_expire(): void
    {
        $user = $this->user();
        $this->demander($user->email);
        $link = $this->lien($user);
        $this->travel(31)->minutes();
        $this->get($link)->assertRedirect(route('mot-de-passe.oublie'))->assertSessionHasErrors('email');
        $this->choisir()->assertRedirect(route('mot-de-passe.oublie'));

        // Expiré pendant que la page était ouverte.
        $this->demander($user->email);
        $this->get($this->lien($user))->assertRedirect(route('mot-de-passe.nouveau'));
        $this->travel(31)->minutes();
        $this->choisir()->assertRedirect(route('mot-de-passe.oublie'));
        self::assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));

        // Déjà utilisé.
        $this->demander($user->email);
        $link = $this->lien($user);
        $this->get($link);
        $this->choisir()->assertRedirect(route('connexion.password'));
        $this->get($link)->assertSessionHasErrors('email');
        $this->choisir('autre-phrase-de-pirate-77')->assertRedirect(route('mot-de-passe.oublie'));
        self::assertTrue(Hash::check(self::NOUVEAU, $user->fresh()->password));
    }

    public function test_lien_d_un_compte_utilise_pour_un_autre(): void
    {
        $attacker = $this->user();
        $victim = $this->user();
        $this->demander($victim->email);
        $this->demander($attacker->email);
        $this->get(str_replace("/lien/{$attacker->id}/", "/lien/{$victim->id}/", $this->lien($attacker)))->assertSessionHasErrors('email');
        $this->get("/mot-de-passe/lien/{$victim->id}/".str_repeat('0', 64))->assertSessionHasErrors('email');
        $this->get('/mot-de-passe/nouveau')->assertRedirect(route('mot-de-passe.oublie'));
        self::assertTrue(Hash::check(self::PASSWORD, $victim->fresh()->password));
    }

    public function test_enumeration_des_comptes_par_le_mot_de_passe_oublie(): void
    {
        $user = $this->user();
        // Le courriel part après la réponse : au moment où elle est prête, rien n'a encore été cherché.
        $queries = [];
        foreach ([$user->email, 'absent@example.test'] as $email) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $kernel = $this->app->make(Kernel::class);
            $request = Request::create('/mot-de-passe/oublie', 'POST', ['email' => $email]);
            $response = $kernel->handle($request);
            $queries[] = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'users') || str_contains($q['query'], 'password_reset')));
            Mail::assertNothingSent();
            self::assertSame(302, $response->getStatusCode());
            self::assertSame(route('mot-de-passe.oublie'), $response->headers->get('Location'));
        }
        self::assertSame([0, 0], $queries);

        $this->flushSession();
        $this->demander('absent@example.test');
        Mail::assertNotSent(MotDePasseOublieMail::class, fn ($mail) => $mail->hasTo('absent@example.test'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'absent@example.test']);
    }

    public function test_double_clic_ne_remplace_pas_le_lien_deja_envoye(): void
    {
        config(['app.url' => 'http://localhost/']);
        $user = $this->user();
        $this->demander($user->email);
        $this->demander($user->email);
        Mail::assertSent(MotDePasseOublieMail::class, 1);
        self::assertStringStartsWith('http://localhost/mot-de-passe/lien/', $this->lien($user));
        $this->get($this->lien($user))->assertRedirect(route('mot-de-passe.nouveau'));
    }

    public function test_deux_utilisations_simultanees_du_meme_lien(): void
    {
        $user = $this->user();
        $token = Password::broker()->createToken($user);
        // L'autre requête consomme le lien juste après la vérification de celle-ci.
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'password_reset_tokens')) {
                DB::table('password_reset_tokens')->delete();
            }
        });
        self::assertFalse(app(AccountPasswordReset::class)->reset($user, $token, self::NOUVEAU, null, null));
        self::assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        Mail::assertNotSent(MotDePasseChangeMail::class);
    }

    public function test_lien_empoisonne_par_l_en_tete_host(): void
    {
        $user = $this->user();
        $this->withHeaders(['Host' => 'pirate.test', 'X-Forwarded-Host' => 'pirate.test'])
            ->post('http://pirate.test/mot-de-passe/oublie', ['email' => $user->email]);
        self::assertStringStartsWith('http://localhost/mot-de-passe/lien/'.$user->id.'/', $this->lien($user));
    }

    public function test_boite_de_courriel_inondee_par_des_demandes(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])->post('/mot-de-passe/oublie', ['email' => $user->email])->status();
            $this->travel(61)->seconds();
        }
        // Réponse inchangée quand le compte a atteint sa limite : elle ne révèle rien.
        self::assertSame([302], array_values(array_unique($statuses)));
        Mail::assertSent(MotDePasseOublieMail::class, 5);
        // La limite vise ce compte seulement : les autres reçoivent toujours leur lien.
        $other = $this->user();
        $this->demander($other->email);
        $this->lien($other);

        for ($i = 0; $i < 6; $i++) {
            $status = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/mot-de-passe/oublie', ['email' => 'absent@example.test'])->status();
        }
        self::assertSame(429, $status);
    }

    public function test_voleur_deja_connecte_expulse_par_la_reinitialisation(): void
    {
        $user = $this->user(['remember_token' => 'jeton-vole']);
        DB::table('sessions')->insert(['id' => 'session-volee', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $user->createToken('extension-chrome', ['read:services']);
        $device = Request::create('/', cookies: [app(KnownDeviceService::class)->cookieName($user) => hash_hmac('sha256', 'appareil-connu|'.$user->id.'|'.$user->password, (string) config('app.key'))]);
        self::assertTrue(app(KnownDeviceService::class)->isKnown($device, $user));

        $this->demander($user->email);
        $this->get($this->lien($user));
        $this->choisir()->assertRedirect(route('connexion.password'));
        $this->assertDatabaseMissing('sessions', ['id' => 'session-volee']);
        self::assertSame(0, $user->tokens()->count());
        self::assertNotSame('jeton-vole', $user->fresh()->remember_token);
        self::assertFalse(app(KnownDeviceService::class)->isKnown($device, $user->fresh()));
    }

    public function test_ancien_mot_de_passe_ne_termine_pas_une_connexion_en_attente_de_code(): void
    {
        $user = $this->user();
        $secret = app(Google2FA::class)->generateSecretKey(32);
        $user->mfa()->create(['type' => 'totp', 'actif' => true, 'totp_secret_serveur' => app(TotpSecretStore::class)->seal($secret)]);
        $this->withSession(['login_email' => $user->email])->post('/connexion/password', ['password' => self::PASSWORD])->assertRedirect(route('mfa.verify'));
        // Pendant ce temps, le titulaire réinitialise son mot de passe depuis un autre appareil.
        self::assertTrue(app(AccountPasswordReset::class)->reset($user->fresh(), Password::broker()->createToken($user), self::NOUVEAU, null, null));
        $this->post('/verification-mfa', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertRedirect(route('connexion'));
        $this->assertGuest();
    }

    public function test_mot_de_passe_qui_ressemble_a_un_hachage(): void
    {
        $user = $this->user();
        $password = Hash::make('peu importe');
        self::assertTrue(app(AccountPasswordReset::class)->reset($user, Password::broker()->createToken($user), $password, null, null));
        self::assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function test_lien_en_attente_annule_par_un_changement_de_mot_de_passe(): void
    {
        $user = $this->user();
        $this->demander($user->email);
        $link = $this->lien($user);
        $this->unlock($user);
        $this->post('/settings/mot-de-passe/compte', ['mot_de_passe_actuel' => self::PASSWORD, 'nouveau_mot_de_passe' => self::NOUVEAU, 'nouveau_mot_de_passe_confirmation' => self::NOUVEAU])->assertSessionHasNoErrors();
        $this->get($link)->assertSessionHasErrors('email');
    }

    public function test_coffre_ancien_non_confisque_avec_la_seule_boite_de_courriel(): void
    {
        [$user] = $this->registeredUser();
        $user->clesUser->forceFill(['master_auth_hash' => null])->save();
        $this->demander($user->email);
        Mail::assertSent(MotDePasseOublieMail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->url === null
            && str_contains($mail->render(), 'ne peut pas être réinitialisé') && ! str_contains($mail->render(), '/lien/'));
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseHas('activity_logs', ['user_id' => $user->id, 'description' => 'Réinitialisation refusée : coffre pas encore activé']);
    }

    public function test_mot_de_passe_faible_refuse_sans_user_le_lien(): void
    {
        $user = $this->user();
        $this->demander($user->email);
        $this->get($this->lien($user));
        $this->choisir('123456789012')->assertSessionHasErrors('nouveau_mot_de_passe');
        $this->choisir(self::NOUVEAU, 'autre-chose-du-tout')->assertSessionHasErrors('nouveau_mot_de_passe');
        $this->choisir($user->email)->assertSessionHasErrors('nouveau_mot_de_passe');
        $this->post('/mot-de-passe/nouveau')->assertSessionHasErrors('nouveau_mot_de_passe');
        $this->post('/mot-de-passe/oublie')->assertSessionHasErrors('email');
        self::assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->choisir()->assertRedirect(route('connexion.password'));
    }

    public function test_comptes_supprimes_et_jamais_verifies(): void
    {
        $deleted = $this->user();
        $deleted->delete();
        $this->demander($deleted->email);
        Mail::assertNotSent(MotDePasseOublieMail::class);

        // Recevoir le lien ne vérifie pas l'adresse : un compte vide occupé par un tiers reste libérable.
        $user = $this->user(['email_verified_at' => null]);
        $this->demander($user->email);
        $this->get($this->lien($user));
        $this->choisir()->assertRedirect(route('connexion.password'));
        self::assertNull($user->fresh()->email_verified_at);
    }

    public function test_personne_connectee_qui_a_oublie_son_mot_de_passe(): void
    {
        $user = $this->user(['oauth_provider' => 'google', 'oauth_id' => 'g-1']);
        $this->actingAs($user)->get('/mot-de-passe/oublie')->assertOk()->assertSee($user->email);
        $this->demander($user->email);
        Mail::assertSent(MotDePasseOublieMail::class, fn ($mail) => str_contains($mail->render(), 'd’habitude avec Google'));
        $this->get($this->lien($user))->assertRedirect(route('mot-de-passe.nouveau'));
        $this->choisir()->assertRedirect(route('connexion.password'));
        $this->assertGuest();
        self::assertSame('google', $user->fresh()->oauth_provider);
    }

    public function test_echec_d_envoi_permet_de_recommencer_tout_de_suite(): void
    {
        $user = $this->user();
        $this->app->instance(MailDeliveryInterface::class, new class implements MailDeliveryInterface
        {
            public function send(string $recipient, Mailable $message): bool
            {
                return false;
            }
        });
        $this->demander($user->email);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'mot_de_passe_oublie']);
    }

    public function test_le_jeton_n_est_ni_en_clair_en_base_ni_dans_une_page(): void
    {
        $user = $this->user();
        $this->demander($user->email);
        $token = basename($this->lien($user));
        self::assertStringNotContainsString($token, (string) json_encode(DB::table('password_reset_tokens')->get()));
        $this->get($this->lien($user));
        $this->get('/mot-de-passe/nouveau')->assertOk()->assertDontSee($token);
        self::assertStringNotContainsString($token, (string) json_encode(DB::table('activity_logs')->get()));
    }
}
