<?php

namespace App\Services\Insights;

use App\Services\Insights\Excel\ClasseurExcel;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Classeur Excel pour l'analyse : une feuille par sujet, une ligne par enregistrement,
 * de vraies dates (heure de l'administration) et de vrais nombres.
 *
 * Par défaut, aucun nom ni courriel : un compte est désigné par son numéro. Les adresses IP
 * et tout ce qui vient d'un coffre (noms, adresses web) ne sont jamais exportés.
 */
final readonly class SpreadsheetExport
{
    public const array PERIODS = [
        '7j' => '7 derniers jours', '30j' => '30 derniers jours', '90j' => '90 derniers jours',
        '12m' => '12 derniers mois', 'tout' => 'Tout l’historique',
    ];

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    public function __construct(public string $period, public bool $identities)
    {
        $today = CarbonImmutable::now(Sql::timezone())->startOfDay();
        $this->to = $today->addDay();
        $this->from = match ($period) {
            '7j' => $today->subDays(6),
            '90j' => $today->subDays(89),
            '12m' => $today->startOfMonth()->subMonths(11),
            'tout' => $this->firstDay() ?? $today,
            default => $today->subDays(29),
        };
    }

    public function filename(): string
    {
        return 'soldier-donnees-'.$this->period.'-'.now(Sql::timezone())->format('Y-m-d').'.xlsx';
    }

    /** @param resource $out */
    public function write($out): void
    {
        $book = new ClasseurExcel($out);
        $book->feuilleTexte('À lire', [
            ['Soldier : données d’analyse', '', 'titre'],
            ['Période', self::PERIODS[$this->period]],
            ['Du', $this->from->format('Y-m-d')],
            ['Au (inclus)', $this->to->subDay()->format('Y-m-d')],
            ['Heure', Sql::timezone()],
            ['Noms et courriels', $this->identities ? 'Inclus : fichier confidentiel, à ne pas partager.' : 'Non inclus : les comptes sont désignés par leur numéro.'],
            ['Coffres', 'Aucun nom, adresse web ou contenu d’élément : seulement des nombres.'],
            ['Connexions', 'Le journal garde 90 jours : les colonnes qui en viennent sont vides avant cette date.'],
            ['Pages vues', 'Anonymes : l’empreinte « Visiteur » change chaque jour.'],
        ]);

        $book->feuille('Par jour', 'ParJour', [
            ['Date', 'date'], ['Visiteurs', 'entier'], ['Visites', 'entier'], ['Pages vues', 'entier'], ['Inscriptions', 'entier'],
            ['Comptes actifs', 'entier'], ['Connexions', 'entier'], ['Connexions refusées', 'entier', 20],
            ['Éléments ajoutés', 'entier', 17], ['Partages envoyés', 'entier', 17],
        ], $this->days());

        $book->feuille('Comptes', 'Comptes', [
            ['Compte', 'entier'], ...($this->identities ? [['Nom', 'texte'], ['Courriel', 'texte', 30]] : []),
            ['Inscrit le', 'dateheure'], ['Origine', 'texte', 14], ['Courriel vérifié', 'booleen', 16], ['Coffre créé', 'booleen', 12],
            ['Authenticator', 'booleen', 14], ['Code par courriel', 'booleen', 17], ['Passkeys', 'entier'], ['Éléments', 'entier'],
            ['Famille payé', 'booleen', 13], ['Famille offert', 'booleen', 14], ['Dernier passage', 'dateheure'], ['Supprimé le', 'dateheure'],
        ], $this->accounts());

        $book->feuille('Familles', 'Familles', [
            ['Groupe', 'entier'], ['Compte propriétaire', 'entier', 20], ['Personnes', 'entier'], ['Créé le', 'dateheure'],
        ], $this->rows(DB::table('family_groups as g')->select('g.id', 'g.owner_id', 'g.created_at')
            ->selectSub(DB::table('family_members')->selectRaw('COUNT(*)')->whereColumn('family_group_id', 'g.id'), 'members'),
            fn ($g) => [$g->id, $g->owner_id, $g->members, $this->local($g->created_at)], 'g.id'));

        $book->feuille('Abonnements', 'Abonnements', [
            ['Compte', 'entier'], ['État', 'texte', 16], ['Début', 'dateheure'], ['Fin', 'dateheure'],
        ], $this->rows(DB::table('subscriptions as s')->select('s.id', 's.user_id', 's.stripe_status', 's.created_at', 's.ends_at'),
            fn ($s) => [$s->user_id, $s->stripe_status, $this->local($s->created_at), $this->local($s->ends_at)], 's.id'));

        $book->feuille('Paiements', 'Paiements', [
            ['Date', 'dateheure'], ['Compte', 'entier'], ['État', 'texte', 14], ['Montant', 'decimal'], ['Devise', 'texte', 9],
        ], $this->rows($this->within(DB::table('stripe_payments as p'), 'p.occurred_at')->select('p.*'),
            fn ($p) => [$this->local($p->occurred_at), $p->user_id, ['paid' => 'Payé', 'failed' => 'Échoué', 'refunded' => 'Remboursé'][$p->status] ?? $p->status,
                $p->amount / 100, strtoupper($p->currency)], 'p.id'));

        $book->feuille('Pages vues', 'PagesVues', [
            ['Date', 'dateheure'], ['Visiteur', 'texte', 19], ['Visite', 'texte', 19], ['Page', 'texte', 28], ['Provenance', 'texte'],
            ['Site d’origine', 'texte'], ['Pays', 'texte', 7], ['Appareil', 'texte', 12], ['Navigateur', 'texte', 12], ['Système', 'texte', 12], ['Connecté', 'booleen'],
        ], $this->rows($this->within(DB::table('site_visits as v'), 'v.created_at')->select('v.*'),
            fn ($v) => [$this->local($v->created_at), $v->visitor, $v->session, Metrics::pageName($v->path), Metrics::sourceName($v->source),
                $v->referrer, $v->country, $v->device, $v->browser, $v->os, (bool) $v->is_member], 'v.id'));

        $book->feuille('Connexions', 'Connexions', [
            ['Date', 'dateheure'], ['Compte', 'entier'], ['Réussie', 'booleen'], ['Type', 'texte', 32], ['Pays', 'texte', 7],
            ['Appareil', 'texte', 12], ['Navigateur', 'texte', 12], ['Système', 'texte', 12],
        ], $this->rows($this->within(DB::table('activity_logs as l'), 'l.created_at')
            ->whereIn('l.action', [...LogCatalog::LOGIN_OK, ...LogCatalog::LOGIN_FAILED])
            ->select('l.id', 'l.user_id', 'l.action', 'l.user_agent', 'l.created_at')->selectRaw("json_extract(l.metadata, '$.pays') AS country"),
            fn ($l) => [$this->local($l->created_at), $l->user_id, in_array($l->action, LogCatalog::LOGIN_OK, true), LogCatalog::label($l->action),
                $l->country, ...array_values(Device::from($l->user_agent))], 'l.id'));

        $book->terminer();
    }

    private function days(): Generator
    {
        $daily = function (string $table, string $measure = 'COUNT(*)', string $filter = '1 = 1'): array {
            $rows = DB::select('SELECT '.Sql::bucket('t.created_at', 'day')." AS day, {$measure} AS n FROM {$table} t
                WHERE t.created_at >= ? AND t.created_at < ? AND {$filter} GROUP BY 1", [$this->from->utc(), $this->to->utc()]);

            return array_column($rows, 'n', 'day');
        };
        $columns = [
            $daily('site_visits', 'COUNT(DISTINCT visitor)'), $daily('site_visits', 'COUNT(DISTINCT session)'), $daily('site_visits'), $daily('users'),
            $daily('activity_logs', 'COUNT(DISTINCT user_id)', LogCatalog::activitySql('t')),
            $daily('activity_logs', filter: 'action IN '.Sql::in(LogCatalog::LOGIN_OK)),
            $daily('activity_logs', filter: 'action IN '.Sql::in(LogCatalog::LOGIN_FAILED)),
            $daily('elements_coffres'), $daily('invitations_partage'),
        ];
        for ($day = $this->from; $day < $this->to; $day = $day->addDay()) {
            $logged = Metrics::logCovers($day->utc());
            yield [$day->format('Y-m-d'), ...array_map(
                fn (array $values, int $i) => in_array($i, [4, 5, 6], true) && ! $logged ? null : (int) ($values[$day->format('Y-m-d 00')] ?? 0),
                $columns, array_keys($columns))];
        }
    }

    private function accounts(): Generator
    {
        $count = fn (string $table) => DB::table($table)->selectRaw('COUNT(*)')->whereColumn("{$table}.user_id", 'u.id');
        $query = DB::table('users as u')->select('u.id', 'u.name', 'u.email', 'u.created_at', 'u.deleted_at', 'u.oauth_provider', 'u.email_verified_at', 'u.family_granted_at')
            ->selectSub($count('cles_user'), 'vault')
            ->selectSub($count('mfa')->where('actif', true)->where('type', 'totp'), 'totp')
            ->selectSub($count('mfa')->where('actif', true)->where('type', 'email'), 'mail')
            ->selectSub($count('passkeys'), 'passkeys')
            ->selectSub($count('subscriptions')->where('type', 'famille')->whereIn('stripe_status', Metrics::ACTIVE_SUBSCRIPTION), 'paid')
            ->selectSub(DB::table('user_presence')->select('last_seen_at')->whereColumn('user_id', 'u.id'), 'seen')
            ->selectSub(DB::table('elements_coffres as e')->join('coffres as c', 'c.id', '=', 'e.coffre_id')->selectRaw('COUNT(*)')
                ->whereColumn('c.user_id', 'u.id')->whereNull('e.deleted_at')->whereNull('c.deleted_at'), 'elements');

        return $this->rows($query, fn ($u) => [
            $u->id, ...($this->identities ? [$u->name, $u->email] : []), $this->local($u->created_at),
            Metrics::originName($u->oauth_provider), $u->email_verified_at !== null, $u->vault > 0,
            $u->totp > 0, $u->mail > 0, $u->passkeys, $u->elements, $u->paid > 0, $u->family_granted_at !== null,
            $this->local($u->seen), $this->local($u->deleted_at),
        ], 'u.id');
    }

    /** Lecture par paquets : la mémoire reste stable. */
    private function rows($query, callable $map, string $key): Generator
    {
        foreach ($query->lazyById(1000, $key, 'id') as $row) {
            yield $map($row);
        }
    }

    private function within($query, string $column)
    {
        return $query->where($column, '>=', $this->from->utc())->where($column, '<', $this->to->utc());
    }

    private function local(?string $utc): ?string
    {
        return $utc ? CarbonImmutable::parse($utc, 'UTC')->tz(Sql::timezone())->format('Y-m-d H:i:s') : null;
    }

    private function firstDay(): ?CarbonImmutable
    {
        $first = collect([DB::table('users')->min('created_at'), DB::table('site_visits')->min('created_at'), DB::table('stripe_payments')->min('occurred_at')])->filter()->min();

        return $first ? CarbonImmutable::parse($first, 'UTC')->tz(Sql::timezone())->startOfDay() : null;
    }
}
