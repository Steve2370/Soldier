<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\StripePayment;
use App\Models\User;
use App\Services\Insights\GeoIp;
use App\Services\Insights\LogCatalog;
use App\Services\Insights\Metrics;
use App\Services\Insights\Period;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Pages d'analyse de l'administration (chiffres : App\Services\Insights\Metrics). */
final class InsightsController extends Controller
{
    /** Anciens onglets de /admin?tab=…, encore dans des favoris. */
    private const array OLD_TABS = ['users' => 'admin.users', 'famille' => 'admin.families', 'emails' => 'admin.emails'];

    public function __construct(private readonly Metrics $metrics) {}

    public function overview(Request $request): View|RedirectResponse
    {
        $tab = $request->query('tab');
        if (is_string($tab) && isset(self::OLD_TABS[$tab])) {
            return redirect()->route(self::OLD_TABS[$tab]);
        }
        $period = Period::fromRequest($request);

        return view('admin.index', [
            'period' => $period,
            'now' => $this->metrics->indicators(...$period->current()),
            'before' => $this->metrics->indicators(...$period->previous()),
            'series' => $this->metrics->overviewSeries($period),
            'totals' => $this->metrics->totals(),
            'watch' => $this->metrics->watchList(),
            'live' => $this->metrics->live(),
            'pages' => $this->metrics->topPages(...$period->current()),
            'sources' => self::named($this->metrics->breakdown($period, 'source'), Metrics::sourceName(...)),
            'countries' => $this->metrics->breakdown($period, 'country', 8),
            'devices' => self::named($this->metrics->breakdown($period, 'device'), ucfirst(...)),
            'browsers' => $this->metrics->breakdown($period, 'browser'),
            'geoip' => is_file(GeoIp::path()),
        ]);
    }

    public function live(): View
    {
        return view('admin.live', [
            'live' => $this->metrics->live(),
            'perMinute' => $this->metrics->perMinute(),
            'pages' => $this->metrics->topPages(now()->subMinutes(5)->toImmutable(), now()->addMinute()->toImmutable(), 8),
            'accounts' => User::join('user_presence as p', 'p.user_id', '=', 'users.id')
                ->where('p.last_seen_at', '>=', now()->subMinutes(15))->orderByDesc('p.last_seen_at')->limit(20)
                ->get(['users.id', 'users.name', 'users.email', 'p.last_seen_at']),
            'logs' => ActivityLog::with('user')->orderByDesc('id')->limit(15)->get(),
        ]);
    }

    public function audience(): View
    {
        $today = now()->toImmutable();
        $period = new Period('30j');
        $day = $this->metrics->activeAccounts($today->subDay(), $today->addMinute());
        $month = $this->metrics->activeAccounts($today->subDays(30), $today->addMinute());

        return view('admin.audience', [
            'active' => [
                'jour' => $day,
                'semaine' => $this->metrics->activeAccounts($today->subDays(7), $today->addMinute()),
                'mois' => $month,
                'fidelite' => $month ? $day / $month : null,
            ],
            'series' => ['actifs' => $this->metrics->activeSeries($period), 'inscriptions' => $period->series('users', 'created_at')],
            'period' => $period,
            'funnel' => $this->metrics->funnel(),
            'protections' => $this->metrics->protections(),
            'origins' => $this->metrics->origins(),
            'extension' => $this->metrics->extensionAccounts(),
            'cohorts' => $this->metrics->cohorts(),
            'heatmap' => $this->metrics->heatmap(),
        ]);
    }

    public function vaults(Request $request): View
    {
        $period = Period::fromRequest($request);

        return view('admin.vaults', [
            'period' => $period,
            'vaults' => $this->metrics->vaults(),
            'sharing' => $this->metrics->sharing(),
            'types' => $this->metrics->elementTypes(),
            'sizes' => $this->metrics->vaultSizes(),
            'invitations' => $this->metrics->invitations($period),
            'actions' => $this->metrics->countActions($period, [...LogCatalog::actionsOf('coffre'), ...LogCatalog::actionsOf('partage')]),
            'series' => [
                'elements' => $period->series('elements_coffres', 'created_at'),
                'partages' => $period->series('invitations_partage', 'created_at'),
            ],
        ]);
    }

    public function finances(Request $request): View
    {
        $period = Period::fromRequest($request);
        $currencies = StripePayment::distinct()->orderBy('currency')->pluck('currency')->all();

        return view('admin.finances', [
            'period' => $period,
            'plans' => $this->metrics->plans(),
            'money' => $this->metrics->money(...$period->current()),
            'moneyBefore' => $this->metrics->money(...$period->previous()),
            'currencies' => $currencies ?: [(string) config('insights.family_currency')],
            'flow' => $this->metrics->subscriptionFlow(...$period->current()),
            'flowBefore' => $this->metrics->subscriptionFlow(...$period->previous()),
            'series' => collect($currencies)->mapWithKeys(fn (string $c) => [$c => $period->series(
                'stripe_payments', 'occurred_at', 'SUM(amount)', "status = 'paid' AND currency = ?", [$c])])->all(),
            'payments' => StripePayment::with(['user' => fn ($q) => $q->withTrashed()])->orderByDesc('occurred_at')->limit(15)->get(),
            'subscriptions' => DB::table('subscriptions as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.type', 'famille')->orderByDesc('s.created_at')->limit(15)
                ->get(['u.id', 'u.name', 'u.deleted_at', 's.stripe_status', 's.ends_at', 's.created_at']),
        ]);
    }

    public function logins(Request $request): View
    {
        $period = Period::fromRequest($request);

        return view('admin.logins', [
            'period' => $period,
            'now' => $this->metrics->logins(...$period->current()),
            'before' => Metrics::logCovers($period->previousStart) ? $this->metrics->logins(...$period->previous()) : null,
            'complete' => Metrics::logCovers($period->start),
            'series' => $this->metrics->overviewSeries($period),
            'methods' => $this->metrics->countActions($period, LogCatalog::LOGIN_OK),
            'reasons' => $this->metrics->countActions($period, LogCatalog::LOGIN_FAILED),
            'suspects' => $this->metrics->suspiciousIps($period),
            'logs' => ActivityLog::with('user')->whereIn('action', [...LogCatalog::LOGIN_OK, ...LogCatalog::LOGIN_FAILED, 'limite_atteinte'])
                ->whereBetween('created_at', $period->current())->orderByDesc('id')->paginate(30)->withQueryString(),
        ]);
    }

    private static function named(array $rows, callable $name): array
    {
        return array_map(fn (array $r) => ['label' => $r['label'] === 'Autres' ? 'Autres' : $name((string) $r['label']), 'value' => $r['value']], $rows);
    }
}
