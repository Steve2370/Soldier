<?php

namespace Tests\Feature\Audit;

use App\Models\ActivityLog;
use App\Models\SiteVisit;
use App\Models\StripePayment;
use App\Models\User;
use App\Services\Billing\StripePaymentRecorder;
use App\Services\Insights\Format;
use App\Services\Insights\LogCatalog;
use App\Services\Insights\Metrics;
use App\Services\Insights\Period;
use App\Services\Insights\SpreadsheetExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuditTestCase;

/** Tableau de bord d'administration : chiffres justes, audience anonyme, aucun contenu de coffre. */
class AdminInsightsTest extends AuditTestCase
{
    private const array PAGES = [
        '/admin', '/admin/en-direct', '/admin/audience', '/admin/coffres', '/admin/finances', '/admin/export',
        '/admin/connexions', '/admin/logs', '/admin/utilisateurs', '/admin/familles', '/admin/courriels',
    ];

    private const string CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        config(['insights.geoip_path' => base_path('tests/Fixtures/geoip/country.mmdb')]);
    }

    private function browse(string $url, array $server = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '24.48.0.9', ...$server])
            ->get($url, ['User-Agent' => self::CHROME]);
    }

    private function log(string $action, ?User $user = null, array $attributes = []): void
    {
        ActivityLog::forceCreate(['user_id' => $user?->id, 'action' => $action, 'description' => 'test',
            'ip_address' => '8.8.8.8', 'user_agent' => self::CHROME, 'created_at' => now(), ...$attributes]);
    }

    private function export(string $query = ''): string
    {
        $file = tempnam(sys_get_temp_dir(), 'soldier-xlsx');
        file_put_contents($file, $this->get('/admin/export/excel'.$query)->assertOk()->streamedContent());
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($file, \ZipArchive::CHECKCONS));
        $xml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $part = $zip->getFromIndex($i);
            self::assertNotFalse(simplexml_load_string($part), $zip->getNameIndex($i));
            $xml .= $part;
        }
        $zip->close();
        unlink($file);

        return $xml;
    }

    // ── Pages ──────────────────────────────────────────────────────────────

    public function test_toutes_les_pages_sans_donnees_et_a_chaque_periode(): void
    {
        $this->actingAsAdmin();
        foreach (self::PAGES as $page) {
            foreach (['', '24h', '7j', '90j', '12m', "'; DROP TABLE users"] as $period) {
                $this->get($page.'?periode='.urlencode($period))->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
            }
        }
        $this->get('/admin?periode[]=x')->assertOk();
        $this->get('/admin/utilisateurs?q[]=x&filtre[]=y')->assertOk();
        $this->get('/admin/utilisateurs/999999')->assertNotFound();
    }

    public function test_anciens_onglets_rediriges(): void
    {
        $this->actingAsAdmin();
        $this->get('/admin?tab=users')->assertRedirect('/admin/utilisateurs');
        $this->get('/admin?tab=famille')->assertRedirect('/admin/familles');
        $this->get('/admin?tab=emails')->assertRedirect('/admin/courriels');
    }

    public function test_rien_du_contenu_d_un_coffre_n_apparait_dans_l_administration(): void
    {
        $owner = $this->user();
        [$vault, $key] = $this->vault($owner);
        DB::table('coffres')->where('id', $vault->id)->update(['nom' => 'NOM-DU-COFFRE-SECRET']);
        $element = $this->element($vault, $key, ['label' => 'ETIQUETTE-SECRETE', 'identifiant' => 'identifiant-secret', 'url' => 'https://site-secret.test']);
        // Tout ce que la ligne contient, en clair ou chiffré.
        $secrets = ['NOM-DU-COFFRE-SECRET', 'ETIQUETTE-SECRETE', 'identifiant-secret', 'site-secret'];
        foreach ((array) DB::table('elements_coffres')->find($element->id) as $value) {
            if (is_string($value) && strlen($value) >= 20 && ! str_starts_with($value, '20')) {
                $secrets[] = $value;
            }
        }
        foreach ((array) DB::table('cles_user')->where('user_id', $owner->id)->first() as $value) {
            if (is_string($value) && strlen($value) >= 40) {
                $secrets[] = $value;
            }
        }
        self::assertGreaterThan(4, count($secrets));

        $this->actingAsAdmin();
        foreach ([...self::PAGES, '/admin/utilisateurs/'.$owner->id] as $page) {
            $html = $this->get($page)->assertOk()->getContent();
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $html, $page);
            }
        }
        $xml = $this->export('?periode=tout&identites=1');
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $xml);
        }
    }

    public function test_recherche_filtres_et_fiche_d_un_compte(): void
    {
        $alice = $this->user(['name' => 'Alice 100%', 'family_granted_at' => now()]);
        $bob = $this->user(['name' => 'Bob', 'email_verified_at' => null]);
        DB::table('mfa')->insert(['user_id' => $bob->id, 'type' => 'totp', 'actif' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->log('connexion', $alice);
        $this->log('connexion_echec', $alice);
        $this->log('connexion', $bob);
        $this->actingAsAdmin();

        $list = fn (string $query) => $this->get('/admin/utilisateurs?'.$query)->assertOk();
        $list('q=100%25')->assertSee('Alice')->assertDontSee('Bob');
        $list('q=%25')->assertSee('Alice')->assertDontSee('Bob');
        $list('filtre=offert')->assertSee('Alice')->assertDontSee('Bob');
        $list('filtre=non_verifie')->assertSee('Bob')->assertDontSee('Alice');
        $list('filtre=sans_mfa')->assertSee('Alice')->assertDontSee('Bob');

        $this->get('/admin/utilisateurs/'.$alice->id)->assertOk()
            ->assertSee('8.8.8.8')->assertSee('1 refus')->assertSee('Chrome')->assertSee('Bob')->assertSee('Mot de passe refusé');
        $this->assertDatabaseHas('activity_logs', ['action' => 'admin_fiche_consultee', 'description' => 'Fiche du compte #'.$alice->id.' consultée']);

        $alice->delete();
        $this->get('/admin/utilisateurs/'.$alice->id)->assertOk()->assertSee('Supprimé le')->assertDontSee('Offrir le forfait Famille');
    }

    public function test_journal_filtre_par_categorie_compte_et_jour(): void
    {
        CarbonImmutable::setTestNow('2026-12-22 17:00:00');
        $this->travelTo('2026-12-22 17:00:00');
        $user = $this->user();
        $this->log('connexion_echec', $user, ['description' => 'refus-du-21', 'created_at' => '2026-12-22 04:30:00']); // 23 h 30 le 21 à Toronto
        $this->log('service_cree', null, ['description' => 'ajout-du-22', 'created_at' => '2026-12-22 05:30:00']);
        $this->actingAsAdmin();
        $this->get('/admin/logs?categorie=connexion')->assertSee('refus-du-21')->assertDontSee('ajout-du-22');
        $this->get('/admin/logs?user_id='.$user->id)->assertSee('refus-du-21')->assertDontSee('ajout-du-22');
        $this->get('/admin/logs?date_from=2026-12-22')->assertSee('ajout-du-22')->assertDontSee('refus-du-21');
        $this->get('/admin/logs?date_to=2026-12-21')->assertSee('refus-du-21')->assertDontSee('ajout-du-22');
        $csv = $this->get('/admin/logs/export?categorie=connexion')->assertOk()->streamedContent();
        self::assertStringContainsString('refus-du-21', $csv);
        self::assertStringNotContainsString('ajout-du-22', $csv);
    }

    // ── Audience ───────────────────────────────────────────────────────────

    public function test_une_page_vue_est_anonyme(): void
    {
        $user = $this->user();
        $this->browse('/pricing?utm_source=Infolettre&email=secret@example.test');
        $this->actingAs($user);
        $this->browse('/pricing');
        self::assertSame(2, SiteVisit::count());

        [$first, $second] = SiteVisit::orderBy('id')->get()->all();
        self::assertSame(['/pricing', 'campagne:infolettre', 'CA', 'Chrome', 'Windows'], [$first->path, $first->source, $first->country, $first->browser, $first->os]);
        self::assertSame([$first->visitor, $first->session, 'campagne:infolettre'], [$second->visitor, $second->session, $second->source]);
        $stored = json_encode(DB::table('site_visits')->get());
        foreach (['24.48.0.9', 'secret@example.test', self::CHROME, $user->email] as $private) {
            self::assertStringNotContainsString($private, $stored);
        }
        self::assertArrayNotHasKey('user_id', (array) DB::table('site_visits')->first());
    }

    public function test_l_empreinte_change_chaque_jour_et_l_ancien_sel_est_perdu(): void
    {
        $this->travelTo('2026-12-21 12:00:00');
        $this->browse('/pricing');
        $old = Cache::get('insights:sel');
        $this->travelTo('2026-12-22 12:00:00');
        $this->browse('/pricing');
        self::assertCount(2, SiteVisit::pluck('visitor')->unique());
        self::assertNotSame($old['sel'], Cache::get('insights:sel')['sel']);
    }

    public function test_le_jeton_d_une_invitation_n_est_pas_garde(): void
    {
        $this->browse('/invitation/jeton-tres-secret');
        self::assertStringNotContainsString('jeton-tres-secret', (string) json_encode(DB::table('site_visits')->get()));
    }

    public function test_ne_compte_ni_robots_ni_admins_ni_refus_de_suivi(): void
    {
        $this->get('/pricing', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
        $this->get('/pricing', ['User-Agent' => self::CHROME, 'DNT' => '1']);
        $this->get('/pricing', ['User-Agent' => self::CHROME, 'Sec-GPC' => '1']);
        $this->get('/pricing', ['User-Agent' => self::CHROME, 'Sec-Purpose' => 'prefetch;prerender']);
        $this->browse('/page-absente');
        $this->actingAsAdmin();
        $this->browse('/pricing');
        $this->browse('/admin');
        self::assertSame(0, SiteVisit::count());
        self::assertSame(1, DB::table('user_presence')->count(), 'Le dernier passage du compte admin est noté.');
    }

    public function test_le_pays_annonce_par_un_visiteur_n_est_pas_cru(): void
    {
        $this->withHeader('CF-Connecting-IP', '8.8.8.8');
        $this->browse('/pricing');
        self::assertSame('CA', SiteVisit::sole()->country);
    }

    public function test_les_visites_expirent_apres_25_mois(): void
    {
        $this->browse('/pricing');
        $this->travel(24)->months();
        $this->artisan('model:prune', ['--model' => [SiteVisit::class]]);
        self::assertSame(1, SiteVisit::count());
        $this->travel(2)->months();
        $this->artisan('model:prune', ['--model' => [SiteVisit::class]]);
        self::assertSame(0, SiteVisit::count());
    }

    // ── Chiffres ───────────────────────────────────────────────────────────

    public function test_les_jours_suivent_l_heure_de_toronto_meme_au_changement_d_heure(): void
    {
        $this->travelTo('2026-11-03 12:00:00');
        // Le 1er novembre 2026 dure 25 h : de 04:00 UTC (heure d'été) à 05:00 UTC le lendemain.
        foreach (['2026-11-01 03:59:59' => '2026-10-31', '2026-11-01 04:00:00' => '2026-11-01',
            '2026-11-02 04:59:59' => '2026-11-01', '2026-11-02 05:00:00' => '2026-11-02'] as $utc => $day) {
            DB::table('users')->delete();
            $this->user(['created_at' => $utc]);
            $series = array_column((new Period('7j'))->series('users', 'created_at'), 'value', 'key');
            self::assertSame([$day => 1], array_filter($series), $utc);
        }
        self::assertCount(7, (new Period('7j'))->series('users', 'created_at'));
    }

    public function test_indicateurs_et_periode_precedente(): void
    {
        $this->travelTo('2026-12-22 17:00:00');
        $old = $this->user(['created_at' => now()->subDays(10)]);
        $new = $this->user(['created_at' => now()->subDay()]);
        $this->log('connexion', $new);
        $this->log('connexion', $old);
        $this->log('connexion_echec', $new);
        $this->log('connexion', $old, ['created_at' => now()->subDays(9)]);
        $visit = ['session' => str_repeat('a', 16), 'path' => '/', 'source' => 'direct', 'device' => 'ordinateur', 'browser' => 'Chrome', 'os' => 'Windows'];
        DB::table('site_visits')->insert([
            [...$visit, 'visitor' => 'v1', 'created_at' => now()->subMinutes(10)],
            [...$visit, 'visitor' => 'v1', 'created_at' => now()],
            [...$visit, 'visitor' => 'v2', 'session' => str_repeat('b', 16), 'created_at' => now()],
        ]);

        $metrics = app(Metrics::class);
        $period = new Period('7j');
        $now = $metrics->indicators(...$period->current());
        self::assertSame([2, 2, 3, 300, .5], [$now['visiteurs'], $now['visites'], $now['pages_vues'], $now['duree'], $now['rebond']]);
        self::assertSame([1, 2, 2, 1], [$now['inscriptions'], $now['actifs'], $now['connexions'], $now['refus']]);
        $before = $metrics->indicators(...$period->previous());
        self::assertSame([1, 1, 1, 0], [$before['inscriptions'], $before['actifs'], $before['connexions'], $before['refus']]);
        // Le journal ne remonte pas à 12 mois : inconnu, pas zéro.
        self::assertNull($metrics->indicators(...(new Period('12m'))->current())['connexions']);
    }

    public function test_adresse_ip_suspecte_a_partir_de_cinq_refus(): void
    {
        $user = $this->user();
        foreach (range(1, 5) as $i) {
            $this->log('connexion_echec', $user, ['ip_address' => '203.0.113.5']);
        }
        foreach (range(1, 4) as $i) {
            $this->log('mfa_echec', $user, ['ip_address' => '203.0.113.4']);
        }
        $this->log('connexion', $user, ['ip_address' => '203.0.113.5']);
        $rows = app(Metrics::class)->suspiciousIps(new Period('24h'));
        self::assertSame([['203.0.113.5', 5, 1, 1]], array_map(fn ($r) => [$r->ip, $r->failures, $r->targets, $r->successes], $rows));
        self::assertSame(1, app(Metrics::class)->watchList()['ip_suspectes']);
        $this->actingAsAdmin()->get('/admin/connexions')->assertSee('203.0.113.5')->assertSee('1 à vérifier');
    }

    /** Une action écrite par le code mais absente du catalogue s'afficherait sous son nom technique. */
    public function test_chaque_action_du_journal_a_un_libelle(): void
    {
        $missing = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all("/ActivityLogService::log\(\s*'([a-z0-9_]+)'/", file_get_contents($file->getPathname()), $found);
            $missing = [...$missing, ...array_filter($found[1], fn ($action) => LogCatalog::label($action) === $action)];
        }
        self::assertSame([], array_values(array_unique($missing)));
    }

    public static function changes(): array
    {
        return [[15, 10, '+50', 1], [5, 10, '−50', -1], [10, 10, 'stable', 0], [3, 0, 'nouveau', 1], [0, 0, 'stable', 0]];
    }

    #[DataProvider('changes')]
    public function test_variation(int $now, int $before, string $text, int $direction): void
    {
        $change = Format::change($now, $before);
        self::assertStringStartsWith($text, $change['text']);
        self::assertSame($direction, $change['direction']);
        self::assertNull(Format::change($now, null));
    }

    // ── Paiements ──────────────────────────────────────────────────────────

    public function test_paiements_stripe_sans_doublon_ni_client_inconnu(): void
    {
        $user = $this->user(['stripe_id' => 'cus_connu']);
        $recorder = app(StripePaymentRecorder::class);
        $invoice = fn (string $id, array $more = []) => ['id' => $id, 'customer' => 'cus_connu', 'currency' => 'cad', 'amount_paid' => 399, 'amount_due' => 399, ...$more];
        $recorder->fromEvent('invoice.payment_failed', $invoice('in_1'), time());
        self::assertSame('failed', StripePayment::sole()->status);
        $recorder->fromEvent('invoice.payment_succeeded', $invoice('in_1'), time());
        $recorder->fromEvent('invoice.payment_succeeded', $invoice('in_1'), time());
        $recorder->fromEvent('invoice.payment_failed', $invoice('in_1'), time()); // arrivé en retard
        $recorder->fromEvent('invoice.payment_succeeded', $invoice('in_2', ['customer' => 'cus_autre_produit']), time());
        $recorder->fromEvent('invoice.payment_succeeded', $invoice('in_3', ['amount_paid' => 0]), time());
        self::assertSame(['paid', 399, $user->id], array_values(StripePayment::sole()->only(['status', 'amount', 'user_id'])));
        $recorder->fromEvent('charge.refunded', ['id' => 'ch_1', 'customer' => 'cus_connu', 'currency' => 'cad', 'amount_refunded' => 399], time());

        $this->actingAsAdmin()->get('/admin/finances')->assertOk()->assertSee('Remboursé')->assertSee(Format::money(399), false);
        self::assertSame(['cad' => ['paid' => 399, 'payments' => 1, 'refunded' => 399, 'failed' => 0]],
            app(Metrics::class)->money(...(new Period('30j'))->current()));
    }

    // ── Export et thème ────────────────────────────────────────────────────

    public function test_export_sans_noms_par_defaut_et_trace(): void
    {
        $user = $this->user(['name' => '=cmd|calc', 'email' => 'export@example.test']);
        $this->log('connexion', $user);
        $this->actingAsAdmin();
        $xml = $this->export();
        foreach ([$user->name, $user->email, '8.8.8.8'] as $private) {
            self::assertStringNotContainsString($private, $xml);
        }
        $this->assertDatabaseHas('activity_logs', ['action' => 'admin_export_excel', 'description' => 'Export Excel : 30 derniers jours, sans noms']);

        $named = $this->export('?identites=1&periode=tout');
        self::assertStringContainsString('export@example.test', $named);
        self::assertStringNotContainsString('<f>', $named, 'Un nom qui commence par « = » reste du texte.');
        $this->getJson('/admin/export/excel?periode=siecle')->assertUnprocessable();
        self::assertStringEndsWith('.xlsx', (new SpreadsheetExport('7j', false))->filename());
    }

    public function test_theme_clair_garde_dans_un_cookie_sur_tout_le_site(): void
    {
        $this->actingAsAdmin();
        $this->get('/admin')->assertSee('data-theme="sombre"', false);
        $this->withUnencryptedCookie('soldier-theme', 'clair')->get('/admin')->assertSee('data-theme="clair"', false);
        $this->withUnencryptedCookie('soldier-theme', '"><script>')->get('/admin')->assertSee('data-theme="sombre"', false);
        foreach (['/settings', '/pricing', '/privacy', '/page-absente'] as $page) {
            $this->withUnencryptedCookie('soldier-theme', 'clair')->get($page)->assertSee('data-theme="clair"', false)->assertSee('content="#f3f7fa"', false);
        }
    }
}
