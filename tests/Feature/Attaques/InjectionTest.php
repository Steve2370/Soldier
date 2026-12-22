<?php

namespace Tests\Feature\Attaques;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/** Contenu piégé, fichiers piégés, pages piégées et fuites d'informations. */
#[Group('attaque')]
class InjectionTest extends LegacySchemaAuditTestCase
{
    private function admin(): User
    {
        $admin = $this->user(['is_admin' => true]);
        $this->actingAs($admin)->withSession(['auth.mfa_verifie' => true, 'zk.preuve' => ['user' => $admin->id, 'at' => time()]]);

        return $admin;
    }

    /** @return array<string, array{string}> */
    public static function injectionsSql(): array
    {
        return [["' OR '1'='1"], ["'; DROP TABLE users; --"], ["%' UNION SELECT password FROM users --"], ['" OR 1=1 --']];
    }

    #[DataProvider('injectionsSql')]
    public function test_injection_sql(string $payload): void
    {
        $user = $this->user();
        $this->withSession(['login_email' => $user->email.$payload])->post('/connexion/password', ['password' => $payload]);
        $this->assertGuest();
        $this->postJson('/api/v2/auth/login', ['email' => $payload, 'password' => $payload]);
        $this->assertGuest();
        $this->admin();
        $html = $this->get('/admin/logs?'.http_build_query(['q' => $payload, 'categorie' => $payload, 'date_from' => $payload, 'user_id' => $payload, 'search' => $payload, 'action' => $payload, 'user' => $payload]))->assertOk()->getContent();
        self::assertStringNotContainsString($user->password, $html);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_script_dans_le_nom_d_un_compte(): void
    {
        $attack = '<script>alert(1)</script><img src=x onerror=alert(2)>';
        $this->user(['name' => $attack]);
        $this->admin();
        foreach (['/admin', '/admin/logs', '/admin/utilisateurs', '/admin/en-direct', '/admin/courriels', '/settings'] as $page) {
            $this->get($page)->assertDontSee('<script>alert(1)', false)->assertDontSee('<img src=x', false);
        }
    }

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return array_map(fn ($p) => [$p], ['/', '/pricing', '/privacy', '/connexion', '/inscription', '/page-absente', '/dashboard', '/services/creer', '/generateur', '/partage', '/corbeille', '/settings', '/settings/sessions', '/admin', '/admin/logs']);
    }

    #[DataProvider('pages')]
    public function test_script_injecte_dans_une_page(string $page): void
    {
        if (! in_array($page, ['/', '/pricing', '/privacy', '/connexion', '/inscription', '/page-absente'], true)) {
            $this->admin();
        }
        $response = $this->get($page);
        $csp = (string) $response->headers->get('Content-Security-Policy');
        self::assertNotSame('', $csp, 'Aucune CSP : tout script injecté s’exécute.');
        preg_match('/script-src ([^;]*)/', $csp, $m);
        self::assertStringNotContainsString("'unsafe-inline'", $m[1]);
        self::assertStringNotContainsString("'unsafe-eval'", $m[1]);
        foreach (["object-src 'none'", "base-uri 'none'", "connect-src 'self'"] as $directive) {
            self::assertStringContainsString($directive, $csp);
        }
        // Nos pages n'ont elles-mêmes besoin d'aucun script ni gestionnaire dans le HTML.
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $response->getContent());
        self::assertDoesNotMatchRegularExpression('/\son(click|input|load|error|change|submit)=/i', $response->getContent());
    }

    public function test_page_affichee_dans_un_cadre_pirate(): void
    {
        $response = $this->get('/connexion');
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_formule_excel_dans_l_export_des_journaux(): void
    {
        $user = $this->user(['name' => '=HYPERLINK("http://pirate.example","clic")']);
        ActivityLog::create(['user_id' => $user->id, 'action' => 'test', 'description' => '@SUM(1+1)*cmd|calc', 'ip_address' => '1.1.1.1', 'user_agent' => "-2+3\"\nx", 'created_at' => now()]);
        $this->admin();
        $csv = $this->get('/admin/logs/export')->assertOk();
        $body = $csv->baseResponse instanceof StreamedResponse ? $csv->streamedContent() : $csv->getContent();
        self::assertDoesNotMatchRegularExpression('/(^|[,;"\n])[=@](HYPERLINK|SUM)/', $body);
        self::assertStringNotContainsString('HYPERLINK("http', $body, 'Les guillemets doivent être doublés.');
    }

    /** @return array<string, array{string}> */
    public static function redirections(): array
    {
        return [['https://pirate.example/'], ['//pirate.example'], ['/\\pirate.example'], ['javascript:alert(1)'], ['/%0d%0aSet-Cookie:x=1']];
    }

    #[DataProvider('redirections')]
    public function test_redirection_vers_un_site_pirate(string $url): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->actingAs($user);
        $redirect = (string) $this->postJson('/coffre/deverrouiller', ['auth_token' => $browser['auth_token'], 'retour' => $url])->json('redirect');
        self::assertNotSame('pirate.example', parse_url($redirect, PHP_URL_HOST));
        self::assertDoesNotMatchRegularExpression('#^(javascript:|//|/\\\\)#i', $redirect);
    }

    public function test_svg_piege_renvoye_par_le_proxy_d_icones(): void
    {
        $this->unlock($this->user());
        Http::fake(['*' => Http::response('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 200, ['Content-Type' => 'image/svg+xml'])]);
        self::assertNotSame('image/svg+xml', $this->get('/favicon?domain=pirate.example')->headers->get('Content-Type'));
    }

    /** @return array<string, array{string}> */
    public static function ciblesInternes(): array
    {
        return array_map(fn ($d) => [$d], ['http://169.254.169.254/latest/meta-data', '127.0.0.1:6379/x', 'localhost/admin', 'file:///etc/passwd', 'a@b/c']);
    }

    #[DataProvider('ciblesInternes')]
    public function test_proxy_d_icones_detourne_vers_le_reseau_interne(string $domain): void
    {
        $this->unlock($this->user());
        $urls = [];
        Http::fake(function ($request) use (&$urls) {
            $urls[] = parse_url($request->url(), PHP_URL_HOST);

            return Http::response('', 404);
        });
        $this->getJson('/favicon?domain='.urlencode($domain));
        self::assertSame([], array_diff($urls, ['www.google.com']));
    }

    public function test_abus_du_proxy_d_icones(): void
    {
        $this->unlock($this->user());
        Http::fake(['*' => Http::response('', 404)]);
        for ($i = 0; $i < 320; $i++) {
            $status = $this->get("/favicon?domain=site$i.example")->status();
        }
        self::assertSame(429, $status);
    }

    /** Vrai fichier sur disque : son type est lu dans son contenu, comme en production. */
    private function fichier(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'attaque');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    public function test_photo_de_profil_piegee(): void
    {
        Storage::fake('public');
        $this->unlock($this->user());
        $files = [
            $this->fichier('shell.php', '<?php system($_GET["c"]);'),
            $this->fichier('photo.png', '<?php system($_GET["c"]);'),
            $this->fichier('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'),
            $this->fichier('page.html', '<script>alert(1)</script>'),
            UploadedFile::fake()->image('enorme.png')->size(5000),
        ];
        foreach ($files as $file) {
            $this->postJson('/settings/avatar', ['avatar' => $file])->assertUnprocessable();
        }
        self::assertSame([], Storage::disk('public')->allFiles());
        $this->postJson('/settings/avatar', ['avatar' => UploadedFile::fake()->image('../../../index.php.png')]);
        foreach (Storage::disk('public')->allFiles() as $stored) {
            self::assertMatchesRegularExpression('#^avatars/[A-Za-z0-9]{40}\.png$#', $stored);
        }
    }

    public function test_requete_forgee_depuis_un_autre_site(): void
    {
        $this->app['env'] = 'local';
        $user = $this->user();
        $this->unlock($user);
        foreach ([['post', '/settings/nom'], ['delete', '/settings/sessions'], ['post', '/deconnexion'], ['delete', '/settings/compte'], ['post', '/famille/creer'], ['post', '/settings/mot-de-passe/compte']] as [$method, $uri]) {
            $this->$method($uri, ['nom' => 'Pirate'])->assertStatus(419);
        }
        self::assertSame($user->name, $user->fresh()->name);
        // Et le navigateur ne joint pas le cookie de session à un envoi venu d'ailleurs.
        self::assertSame('lax', config('session.same_site'));
        self::assertTrue(config('session.http_only'));
    }

    public function test_faux_message_de_stripe(): void
    {
        $user = $this->user(['stripe_id' => 'cus_victime']);
        $this->postJson('/stripe/webhook', ['type' => 'customer.subscription.created', 'data' => ['object' => ['customer' => 'cus_victime', 'status' => 'active']]], ['Stripe-Signature' => 't=1,v1=faux'])->assertForbidden();
        self::assertFalse($user->fresh()->hasFamilyPlan());
    }

    public function test_base_de_donnees_volee(): void
    {
        [$user, $browser] = $this->registeredUser();
        $element = BrowserClient::element($browser['data_key'], ['label' => 'Banque-Unique', 'url' => null, 'donnees' => ['mot_de_passe' => 'Secret-Unique-42', 'identifiant' => 'identifiant-unique']]);
        $this->unlock($user);
        $this->postJson('/coffre/elements', ['coffre_id' => $user->coffres()->sole()->id, 'type' => 'login', ...BrowserClient::upload($element)])->assertCreated();
        $token = $user->createToken('extension-chrome')->plainTextToken;
        $dump = '';
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type='table'") as $table) {
            $dump .= json_encode(DB::table($table->name)->get(), JSON_UNESCAPED_SLASHES);
        }
        foreach (['Banque-Unique', 'Secret-Unique-42', 'identifiant-unique', self::MASTER, self::PASSWORD, $browser['auth_token'], base64_encode($browser['kek']), explode('|', $token)[1]] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_secret_en_clair_envoye_au_serveur(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        $this->postJson('/coffre/elements', ['coffre_id' => $user->coffres()->sole()->id, 'type' => 'login', 'payload_encrypted' => '{"mot_de_passe":"clair"}', 'item_key_encrypted' => 'clair'])->assertUnprocessable();
        $this->actingAs($user)->postJson('/coffre/deverrouiller', ['auth_token' => BrowserClient::account('x')['auth_token'], 'master_password' => self::MASTER])->assertUnprocessable();
    }

    public function test_donnees_du_coffre_gardees_en_cache(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        foreach (['/coffre/cles', '/coffre/donnees', '/dashboard', '/settings'] as $uri) {
            self::assertStringContainsString('no-', (string) $this->get($uri)->headers->get('Cache-Control'), $uri);
        }
        self::assertStringContainsString('no-store', (string) $this->getJson('/coffre/cles')->headers->get('Cache-Control'));
    }

    public function test_adresses_en_clair_dans_les_journaux(): void
    {
        $this->postJson('/inscription', ['name' => 'Camille', 'email' => 'camille@example.test', 'password' => 'velours-tambour-92-orage',
            'password_confirmation' => 'velours-tambour-92-orage', ...BrowserClient::account(self::MASTER)['upload']])->assertCreated();
        self::assertSame(0, ActivityLog::where('description', 'like', '%@%')->count());
    }

    public function test_journaux_gardes_plus_longtemps_que_promis(): void
    {
        ActivityLog::create(['action' => 'vieux', 'description' => 'x', 'created_at' => now()->subDays(91)]);
        ActivityLog::create(['action' => 'recent', 'description' => 'x', 'created_at' => now()->subDays(89)]);
        Artisan::call('model:prune', ['--model' => [ActivityLog::class]]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'vieux']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'recent']);
    }

    public function test_liste_des_sites_utilises_lue_dans_le_cache(): void
    {
        config(['cache.default' => 'database']);
        $this->unlock($this->user());
        Http::fake(['*' => Http::response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))]);
        $this->get('/favicon?domain=site-tres-prive.example');
        self::assertNotSame(0, DB::table('cache')->count());
        self::assertStringNotContainsString('site-tres-prive', (string) json_encode(DB::table('cache')->get()));
    }

    public function test_details_techniques_dans_une_erreur(): void
    {
        config(['app.debug' => false]);
        \Route::get('/panne-test', fn () => throw new \RuntimeException('detail-interne-secret'));
        $this->get('/panne-test')->assertStatus(500)->assertDontSee('detail-interne-secret')->assertDontSee('vendor/laravel');
        $this->getJson('/panne-test')->assertStatus(500)->assertDontSee('detail-interne-secret');
    }
}
