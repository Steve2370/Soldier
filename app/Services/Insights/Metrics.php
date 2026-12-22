<?php

namespace App\Services\Insights;

use App\Models\ActivityLog;
use App\Models\StripePayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Chiffres du tableau de bord d'administration.
 *
 * Zero-knowledge : on ne compte que ce que le serveur sait déjà (nombre, type et date des
 * éléments). Les noms, adresses web et contenus des coffres ne sont jamais lus ici.
 *
 * Le journal ne garde que 90 jours. Un indicateur tiré du journal vaut donc null quand la
 * période demandée commence plus tôt : mieux vaut « inconnu » qu'un faux zéro.
 */
final class Metrics
{
    /** Au moins autant d'échecs depuis une même adresse IP : essais de mots de passe probables. */
    public const int SUSPICIOUS_FAILURES = 5;

    public const array ELEMENT_TYPES = [
        'login' => 'Identifiants', 'carte' => 'Cartes', 'note' => 'Notes',
        'identite' => 'Identités', 'cles' => 'Clés', 'autre' => 'Autres',
    ];

    public const array ACTIVE_SUBSCRIPTION = ['active', 'trialing'];

    public const array LATE_SUBSCRIPTION = ['past_due', 'unpaid', 'incomplete'];

    public static function logCovers(CarbonImmutable $from): bool
    {
        return $from >= CarbonImmutable::now()->subDays(ActivityLog::RETENTION_JOURS);
    }

    // ── Vue d'ensemble ─────────────────────────────────────────────────────

    /** @return array<string, int|float|null> */
    public function indicators(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $b = [$from, $to];
        $views = DB::selectOne('SELECT COUNT(*) AS pages, COUNT(DISTINCT session) AS visits FROM site_visits WHERE created_at >= ? AND created_at < ?', $b);
        $sessions = DB::selectOne('SELECT COUNT(*) AS n, SUM(views = 1) AS bounces, AVG(seconds) AS duration FROM (
            SELECT COUNT(*) AS views, '.Sql::seconds('MIN(created_at)', 'MAX(created_at)').' AS seconds
            FROM site_visits WHERE created_at >= ? AND created_at < ? GROUP BY session)', $b);
        $count = fn (string $table, string $column) => $this->between(DB::table($table), $column, $from, $to)->count();
        $logged = self::logCovers($from);
        $log = fn (array $actions) => $logged ? $this->between(DB::table('activity_logs'), 'created_at', $from, $to)->whereIn('action', $actions)->count() : null;

        return [
            'visiteurs' => $this->visitors($from, $to),
            'visites' => (int) $views->visits,
            'pages_vues' => (int) $views->pages,
            'duree' => $sessions->n ? (int) round((float) $sessions->duration) : null,
            'rebond' => $sessions->n ? $sessions->bounces / $sessions->n : null,
            'inscriptions' => $count('users', 'created_at'),
            'actifs' => $logged ? $this->activeAccounts($from, $to) : null,
            'connexions' => $log(LogCatalog::LOGIN_OK),
            'refus' => $log(LogCatalog::LOGIN_FAILED),
            'elements' => $count('elements_coffres', 'created_at'),
            'partages' => $count('invitations_partage', 'created_at'),
            'abonnements' => $this->between(DB::table('subscriptions'), 'created_at', $from, $to)
                ->whereNotIn('stripe_status', ['incomplete', 'incomplete_expired'])->count(),
        ];
    }

    /** @return array<string, list<array{key: string, value: int}>> */
    public function overviewSeries(Period $p): array
    {
        return [
            'visiteurs' => $this->visitorSeries($p),
            'pages_vues' => $p->series('site_visits', 'created_at'),
            'inscriptions' => $p->series('users', 'created_at'),
            'actifs' => $this->activeSeries($p),
            'connexions' => $p->series('activity_logs', 'created_at', 'COUNT(*)', 'action IN '.Sql::in(LogCatalog::LOGIN_OK)),
            'refus' => $p->series('activity_logs', 'created_at', 'COUNT(*)', 'action IN '.Sql::in(LogCatalog::LOGIN_FAILED)),
            'elements' => $p->series('elements_coffres', 'created_at'),
        ];
    }

    /** Ce qui demande une action, toutes périodes confondues. */
    public function watchList(): array
    {
        return [
            'ip_suspectes' => count(DB::select('SELECT ip_address FROM activity_logs WHERE action IN '.Sql::in(LogCatalog::LOGIN_FAILED).'
                AND ip_address IS NOT NULL AND created_at >= ? GROUP BY ip_address HAVING COUNT(*) >= '.self::SUSPICIOUS_FAILURES, [now()->subDay()])),
            'paiements_en_retard' => DB::table('subscriptions')->whereIn('stripe_status', self::LATE_SUBSCRIPTION)->count(),
            'abonnements_orphelins' => DB::table('subscriptions as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->whereNotNull('u.deleted_at')->whereNotIn('s.stripe_status', ['canceled', 'incomplete_expired'])->count(),
            'admins_sans_mfa' => $this->accounts()->where('is_admin', true)
                ->whereNotIn('id', DB::table('mfa')->where('actif', true)->where('type', 'totp')->select('user_id'))->count(),
            'coffres_a_renouveler' => DB::table('coffres')->whereNull('deleted_at')->where('rotation_requise', true)->count(),
            'elements_anciens' => $this->elements()->where('version_schema', '<', 2)->count(),
        ];
    }

    /** Compteurs de toujours, en tête de page. */
    public function totals(): array
    {
        return [
            'comptes' => $this->accounts()->count(),
            'elements' => $this->elements()->count(),
            'payants' => $this->payingAccounts(),
            'familles' => DB::table('family_groups')->count(),
        ];
    }

    public function live(): array
    {
        $since = now()->subMinutes(5);

        return [
            'visiteurs' => DB::table('site_visits')->where('created_at', '>=', $since)->distinct()->count('visitor'),
            'comptes' => DB::table('user_presence')->where('last_seen_at', '>=', $since)->count(),
        ];
    }

    /** Pages vues par minute sur les 30 dernières minutes. */
    public function perMinute(): array
    {
        $start = CarbonImmutable::now(Sql::timezone())->startOfMinute()->subMinutes(29);
        $counts = DB::table('site_visits')->where('created_at', '>=', $start->utc())->pluck('created_at')
            ->countBy(fn ($at) => CarbonImmutable::parse($at, 'UTC')->tz(Sql::timezone())->format('Y-m-d\TH:i'));

        return array_map(function (int $i) use ($start, $counts) {
            $key = $start->addMinutes($i)->format('Y-m-d\TH:i');

            return ['key' => $key, 'value' => $counts[$key] ?? 0];
        }, range(0, 29));
    }

    public function topPages(CarbonImmutable $from, CarbonImmutable $to, int $limit = 10): array
    {
        return $this->between(DB::table('site_visits'), 'created_at', $from, $to)
            ->groupBy('path')->selectRaw('path, COUNT(*) AS value')->orderByDesc('value')->orderBy('path')->limit($limit)->get()
            ->map(fn ($r) => ['label' => self::pageName($r->path), 'value' => (int) $r->value])->all();
    }

    /** Visites par provenance, appareil, navigateur ou pays. $column est une constante du code. */
    public function breakdown(Period $p, string $column, int $limit = 6): array
    {
        $rows = $this->between(DB::table('site_visits'), 'created_at', ...$p->current())
            ->groupBy($column)->selectRaw("{$column} AS label, COUNT(DISTINCT session) AS value")->orderByDesc('value')->get()
            ->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value])->all();
        $rest = array_sum(array_column(array_slice($rows, $limit), 'value'));

        return [...array_slice($rows, 0, $limit), ...($rest ? [['label' => 'Autres', 'value' => $rest]] : [])];
    }

    // ── Audience ───────────────────────────────────────────────────────────

    public function activeAccounts(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::selectOne('SELECT COUNT(DISTINCT l.user_id) AS n FROM activity_logs l
            WHERE l.created_at >= ? AND l.created_at < ? AND '.LogCatalog::activitySql('l'), [$from, $to])->n;
    }

    /** Du compte créé au coffre utilisé : chaque étape compte les comptes existants qui l'ont franchie. */
    public function funnel(): array
    {
        $month = now()->subDays(30);

        return [
            ['label' => 'Comptes', 'value' => $this->accounts()->count()],
            ['label' => 'Courriel vérifié', 'value' => $this->accounts()->whereNotNull('email_verified_at')->count()],
            ['label' => 'Coffre créé', 'value' => $this->accounts()->whereIn('id', DB::table('cles_user')->select('user_id'))->count()],
            ['label' => 'Au moins un élément', 'value' => $this->accounts()->whereIn('id', $this->elements()
                ->join('coffres', 'coffres.id', '=', 'elements_coffres.coffre_id')->select('coffres.user_id'))->count()],
            ['label' => 'Vus ces 30 jours', 'value' => $this->accounts()->whereIn('id', DB::table('user_presence')->where('last_seen_at', '>=', $month)->select('user_id'))->count()],
        ];
    }

    public function protections(): array
    {
        $with = fn (Builder $ids) => $this->accounts()->whereIn('id', $ids)->count();

        return [
            ['label' => 'Authenticator', 'value' => $with(DB::table('mfa')->where('actif', true)->where('type', 'totp')->select('user_id'))],
            ['label' => 'Code par courriel', 'value' => $with(DB::table('mfa')->where('actif', true)->where('type', 'email')->select('user_id'))],
            ['label' => 'Passkey', 'value' => $with(DB::table('passkeys')->select('user_id'))],
            ['label' => 'Aucun second facteur', 'value' => $this->withoutSecondFactor($this->accounts())->count()],
        ];
    }

    public function withoutSecondFactor(Builder $users): Builder
    {
        return $users->whereNotIn('users.id', DB::table('mfa')->where('actif', true)->select('user_id'))
            ->whereNotIn('users.id', DB::table('passkeys')->whereNotNull('user_id')->select('user_id'));
    }

    public function origins(): array
    {
        return $this->accounts()->groupBy('oauth_provider')->selectRaw('oauth_provider AS label, COUNT(*) AS value')->orderByDesc('value')->get()
            ->map(fn ($r) => ['label' => self::originName($r->label, 'Courriel et mot de passe'), 'value' => (int) $r->value])->all();
    }

    public static function originName(?string $provider, string $none = 'Courriel'): string
    {
        return match ($provider) {
            null, '' => $none,
            'github' => 'GitHub',
            default => ucfirst($provider),
        };
    }

    public function extensionAccounts(): int
    {
        return DB::table('personal_access_tokens')->where('name', 'extension-chrome')
            ->where('last_used_at', '>=', now()->subDays(30))->distinct()->count('tokenable_id');
    }

    /** Par semaine d'inscription (8 dernières) : part des comptes encore actifs 1 à 7 semaines plus tard. */
    public function cohorts(): array
    {
        $tz = Sql::timezone();
        $monday = CarbonImmutable::now($tz)->startOfWeek(CarbonImmutable::MONDAY);
        $first = $monday->subWeeks(7);
        $week = fn (string $at) => CarbonImmutable::parse($at, 'UTC')->tz($tz)->startOfWeek(CarbonImmutable::MONDAY)->format('Y-m-d');

        $groups = $this->accounts()->where('created_at', '>=', $first->utc())->orderBy('created_at')->get(['id', 'created_at'])
            ->groupBy(fn ($u) => $week($u->created_at));
        $active = [];
        foreach (DB::select('SELECT DISTINCT l.user_id, '.Sql::bucket('l.created_at', 'day').' AS day FROM activity_logs l
            WHERE l.created_at >= ? AND '.LogCatalog::activitySql('l'), [$first->utc()]) as $r) {
            $active[$r->user_id][CarbonImmutable::createFromFormat('!Y-m-d H', $r->day, $tz)->startOfWeek(CarbonImmutable::MONDAY)->format('Y-m-d')] = true;
        }

        $rows = [];
        foreach ($groups as $start => $users) {
            $begin = CarbonImmutable::parse($start, $tz);
            $rates = [];
            for ($k = 1; $k <= 7 && $begin->addWeeks($k) <= $monday; $k++) {
                $key = $begin->addWeeks($k)->format('Y-m-d');
                $rates[] = $users->filter(fn ($u) => isset($active[$u->id][$key]))->count() / $users->count();
            }
            $rows[] = ['week' => $begin, 'signups' => $users->count(), 'rates' => $rates];
        }

        return $rows;
    }

    /** Pages vues par jour de la semaine (0 = lundi) et par heure, sur 30 jours. */
    public function heatmap(): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        foreach (DB::select('SELECT '.Sql::weekday('created_at').' AS d, '.Sql::hour('created_at').' AS h, COUNT(*) AS n
            FROM site_visits WHERE created_at >= ? GROUP BY 1, 2', [now()->subDays(30)]) as $r) {
            $grid[$r->d][$r->h] = (int) $r->n;
        }

        return $grid;
    }

    // ── Coffres, partages et familles ──────────────────────────────────────

    public function vaults(): array
    {
        $elements = $this->elements()->count();
        $owners = $this->accounts()->whereIn('id', DB::table('coffres')->whereNull('deleted_at')->select('user_id'))->count();

        return [
            'elements' => $elements,
            'coffres' => DB::table('coffres')->whereNull('deleted_at')->count(),
            'par_compte' => $owners ? $elements / $owners : null,
            'corbeille' => DB::table('elements_coffres')->whereNotNull('deleted_at')->count(),
            'v2' => $elements ? $this->elements()->where('version_schema', '>=', 2)->count() / $elements : null,
        ];
    }

    public function elementTypes(): array
    {
        return $this->elements()->groupBy('type')->selectRaw('type, COUNT(*) AS value')->orderByDesc('value')->get()
            ->map(fn ($r) => ['label' => self::ELEMENT_TYPES[$r->type] ?? $r->type, 'value' => (int) $r->value])->all();
    }

    /** Combien de comptes ont 0, 1 à 5, 6 à 20… éléments. */
    public function vaultSizes(): array
    {
        $rows = DB::select('SELECT CASE WHEN n = 0 THEN 0 WHEN n <= 5 THEN 1 WHEN n <= 20 THEN 2 WHEN n <= 50 THEN 3 ELSE 4 END AS bin, COUNT(*) AS value
            FROM (SELECT u.id, COUNT(e.id) AS n FROM users u
                LEFT JOIN coffres c ON c.user_id = u.id AND c.deleted_at IS NULL
                LEFT JOIN elements_coffres e ON e.coffre_id = c.id AND e.deleted_at IS NULL
                WHERE u.deleted_at IS NULL GROUP BY u.id) GROUP BY bin');
        $counts = array_column($rows, 'value', 'bin');

        return array_map(fn (string $label, int $bin) => ['label' => $label, 'value' => (int) ($counts[$bin] ?? 0)],
            ['Aucun élément', '1 à 5', '6 à 20', '21 à 50', 'Plus de 50'], range(0, 4));
    }

    public function sharing(): array
    {
        $valid = fn (Builder $q) => $q->where(fn ($w) => $w->whereNull('expire_le')->orWhere('expire_le', '>', now()));

        return [
            'elements' => $valid(DB::table('partages_elements'))->count(),
            'coffres' => $valid(DB::table('shares_coffre')->where('statut', 'accepte')->whereNull('family_group_id'))->count(),
            'en_attente' => DB::table('invitations_partage')->where('statut', 'en_attente')->where('expire_le', '>', now())->count(),
        ];
    }

    public function invitations(Period $p): array
    {
        $labels = ['en_attente' => 'En attente', 'acceptee' => 'Acceptées', 'refusee' => 'Refusées', 'expiree' => 'Expirées'];
        // Une invitation périmée garde « en_attente » dans la base tant que personne ne l'ouvre.
        $rows = $this->between(DB::table('invitations_partage'), 'created_at', ...$p->current())
            ->selectRaw("CASE WHEN statut = 'en_attente' AND expire_le <= ? THEN 'expiree' ELSE statut END AS etat, COUNT(*) AS value", [now()->format('Y-m-d H:i:s')])
            ->groupBy('etat')->pluck('value', 'etat');

        return collect($labels)->map(fn ($label, $key) => ['label' => $label, 'value' => (int) ($rows[$key] ?? 0)])->values()->all();
    }

    // ── Finances ───────────────────────────────────────────────────────────

    public function payingAccounts(): int
    {
        return DB::table('subscriptions as s')->join('users as u', 'u.id', '=', 's.user_id')->whereNull('u.deleted_at')
            ->where('s.type', 'famille')->whereIn('s.stripe_status', self::ACTIVE_SUBSCRIPTION)->distinct()->count('s.user_id');
    }

    /** État actuel des forfaits. */
    public function plans(): array
    {
        $subs = fn () => DB::table('subscriptions')->where('type', 'famille');
        $accounts = $this->accounts()->whereNotNull('email_verified_at')->count();
        $paying = $this->payingAccounts();

        return [
            'payants' => $paying,
            'essais' => $subs()->where('stripe_status', 'trialing')->count(),
            'fin_prevue' => $subs()->whereIn('stripe_status', self::ACTIVE_SUBSCRIPTION)->where('ends_at', '>', now())->count(),
            'en_retard' => $subs()->whereIn('stripe_status', self::LATE_SUBSCRIPTION)->count(),
            'offerts' => $this->accounts()->whereNotNull('family_granted_at')->count(),
            'conversion' => $accounts ? $paying / $accounts : null,
            // Un abonnement en essai ou déjà résilié ne rapportera pas le mois prochain.
            'mensuel' => $subs()->where('stripe_status', 'active')->whereNull('ends_at')->count() * (int) config('insights.family_price_cents'),
        ];
    }

    /** @return array<string, array{paid: int, payments: int, refunded: int, failed: int}> par devise, en cents */
    public function money(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $money = [];
        foreach ($this->between(DB::table('stripe_payments'), 'occurred_at', $from, $to)
            ->groupBy('currency', 'status')->orderBy('currency')
            ->selectRaw('currency, status, COUNT(*) AS n, SUM(amount) AS total')->get() as $r) {
            $money[$r->currency] ??= ['paid' => 0, 'payments' => 0, 'refunded' => 0, 'failed' => 0];
            if ($r->status === StripePayment::PAID) {
                $money[$r->currency]['paid'] = (int) $r->total;
                $money[$r->currency]['payments'] = (int) $r->n;
            } elseif ($r->status === StripePayment::REFUNDED) {
                $money[$r->currency]['refunded'] = (int) $r->total;
            } else {
                $money[$r->currency]['failed'] = (int) $r->n;
            }
        }

        return $money;
    }

    public function subscriptionFlow(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $subs = fn (string $column) => $this->between(DB::table('subscriptions')->where('type', 'famille'), $column, $from, $to);

        return [
            'nouveaux' => $subs('created_at')->whereNotIn('stripe_status', ['incomplete', 'incomplete_expired'])->count(),
            'termines' => $subs('ends_at')->where('ends_at', '<=', now())->count(),
        ];
    }

    // ── Connexions ─────────────────────────────────────────────────────────

    public function logins(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ok = Sql::in(LogCatalog::LOGIN_OK);
        $failed = Sql::in(LogCatalog::LOGIN_FAILED);
        $r = DB::selectOne("SELECT SUM(action IN {$ok}) AS ok, SUM(action IN {$failed}) AS failed,
            COUNT(DISTINCT CASE WHEN action IN {$ok} THEN user_id END) AS accounts, SUM(action = 'limite_atteinte') AS limited
            FROM activity_logs WHERE created_at >= ? AND created_at < ?", [$from, $to]);
        $total = $r->ok + $r->failed;

        return [
            'reussies' => (int) $r->ok, 'refusees' => (int) $r->failed, 'comptes' => (int) $r->accounts,
            'limites' => (int) $r->limited, 'taux' => $total ? $r->failed / $total : null,
        ];
    }

    /** @param list<string> $actions */
    public function countActions(Period $p, array $actions): array
    {
        return $this->between(DB::table('activity_logs'), 'created_at', ...$p->current())->whereIn('action', $actions)
            ->groupBy('action')->selectRaw('action, COUNT(*) AS value')->orderByDesc('value')->get()
            ->map(fn ($r) => ['label' => LogCatalog::label($r->action), 'value' => (int) $r->value])->all();
    }

    /** Adresses IP qui échouent souvent, avec le nombre de comptes visés et de réussites. */
    public function suspiciousIps(Period $p, int $limit = 12): array
    {
        $failed = Sql::in(LogCatalog::LOGIN_FAILED);

        return DB::select("SELECT ip_address AS ip, SUM(action IN {$failed}) AS failures,
                COUNT(DISTINCT CASE WHEN action IN {$failed} THEN COALESCE(user_id, 0) END) AS targets,
                SUM(action IN ".Sql::in(LogCatalog::LOGIN_OK).") AS successes,
                MAX(CASE WHEN action IN {$failed} THEN created_at END) AS last_at, MAX(json_extract(metadata, '$.pays')) AS country
            FROM activity_logs WHERE ip_address IS NOT NULL AND created_at >= ? AND created_at < ?
            GROUP BY ip_address HAVING failures >= ".self::SUSPICIOUS_FAILURES." ORDER BY failures DESC LIMIT {$limit}", $p->current());
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    public static function pageName(string $path): string
    {
        return [
            '/' => 'Accueil', '/welcome' => 'Accueil (invités)', '/pricing' => 'Tarifs', '/pricing/succes' => 'Paiement confirmé',
            '/privacy' => 'Confidentialité', '/connexion' => 'Connexion : courriel', '/connexion/password' => 'Connexion : mot de passe',
            '/inscription' => 'Inscription', '/verification-mfa' => 'Code MFA', '/email/verify' => 'Courriel à vérifier',
            '/deverrouiller' => 'Déverrouillage', '/dashboard' => 'Coffre', '/corbeille' => 'Corbeille',
            '/services/creer' => 'Nouvel élément', '/services/{element}' => 'Fiche d’un élément', '/services/{element}/modifier' => 'Modifier un élément',
            '/generateur' => 'Générateur', '/partage' => 'Partage', '/famille' => 'Famille', '/invitation/{token}' => 'Invitation',
            '/settings' => 'Paramètres', '/settings/sessions' => 'Appareils connectés',
        ][$path] ?? $path;
    }

    public static function sourceName(?string $source): string
    {
        return match (true) {
            str_starts_with((string) $source, 'campagne:') => 'Campagne « '.substr((string) $source, 9).' »',
            default => [
                'direct' => 'Accès direct', 'recherche' => 'Moteurs de recherche', 'reseaux' => 'Réseaux sociaux', 'courriel' => 'Courriel',
                'site' => 'Autres sites', 'github' => 'GitHub', 'chrome' => 'Chrome Web Store',
            ][$source] ?? (string) $source,
        };
    }

    public function accounts(): Builder
    {
        return DB::table('users')->whereNull('users.deleted_at');
    }

    private function elements(): Builder
    {
        return DB::table('elements_coffres')->whereNull('elements_coffres.deleted_at');
    }

    private function between(Builder $query, string $column, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query->where($column, '>=', $from)->where($column, '<', $to);
    }

    /** L'empreinte change chaque jour : les visiteurs d'une période sont la somme des uniques de chaque jour. */
    private function visitors(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::selectOne('SELECT COALESCE(SUM(n), 0) AS n FROM (SELECT COUNT(DISTINCT visitor) AS n FROM site_visits
            WHERE created_at >= ? AND created_at < ? GROUP BY '.Sql::bucket('created_at', 'day').')', [$from, $to])->n;
    }

    private function visitorSeries(Period $p): array
    {
        if ($p->unit !== 'month') {
            return $p->series('site_visits', 'created_at', 'COUNT(DISTINCT visitor)');
        }

        return $p->fill(DB::select('SELECT bucket, SUM(n) AS value FROM (
            SELECT '.Sql::bucket('MIN(created_at)', 'month').' AS bucket, COUNT(DISTINCT visitor) AS n FROM site_visits
            WHERE created_at >= ? AND created_at < ? GROUP BY '.Sql::bucket('created_at', 'day').') GROUP BY bucket', $p->current()));
    }

    public function activeSeries(Period $p): array
    {
        return $p->fill(DB::select('SELECT '.Sql::bucket('l.created_at', $p->unit).' AS bucket, COUNT(DISTINCT l.user_id) AS value
            FROM activity_logs l WHERE l.created_at >= ? AND l.created_at < ? AND '.LogCatalog::activitySql('l').' GROUP BY 1', $p->current()));
    }
}
