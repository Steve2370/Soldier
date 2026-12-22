<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\StripePayment;
use App\Models\User;
use App\Services\Insights\Device;
use App\Services\Insights\LogCatalog;
use App\Services\Insights\Metrics;
use App\Services\Insights\Sql;
use App\Services\Logs\ActivityLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Comptes et groupes Famille. Rien de ce que contient un coffre n'est lu : seulement des nombres. */
final class DirectoryController extends Controller
{
    public const array FILTERS = [
        '' => 'Tous', 'payant' => 'Famille payé', 'offert' => 'Famille offert', 'sans_mfa' => 'Sans second facteur',
        'non_verifie' => 'Courriel non vérifié', 'inactif' => 'Inactifs 30 j', 'admin' => 'Admins',
    ];

    public function users(Request $request, Metrics $metrics): View
    {
        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $filter = $request->query('filtre');
        $filter = is_string($filter) && isset(self::FILTERS[$filter]) ? $filter : '';

        $query = self::withFacts(User::query());
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->whereRaw("(users.name LIKE ? ESCAPE '\\' OR users.email LIKE ? ESCAPE '\\')", [$like, $like]);
        }
        match ($filter) {
            'payant' => $query->whereHas('subscriptions', fn ($q) => $q->where('type', 'famille')->whereIn('stripe_status', Metrics::ACTIVE_SUBSCRIPTION)),
            'offert' => $query->whereNotNull('family_granted_at'),
            'sans_mfa' => $metrics->withoutSecondFactor($query->getQuery()),
            'non_verifie' => $query->whereNull('email_verified_at'),
            'inactif' => $query->whereNotIn('users.id', DB::table('user_presence')->where('last_seen_at', '>=', now()->subDays(30))->select('user_id')),
            'admin' => $query->where('is_admin', true),
            default => null,
        };

        return view('admin.users', [
            'users' => $query->orderByDesc('users.id')->paginate(25)->withQueryString(),
            'search' => $search, 'filter' => $filter, 'filters' => self::FILTERS,
        ]);
    }

    /** @param int $id numéro du compte, supprimé ou non (pas de liaison de modèle : elle cacherait les comptes supprimés) */
    public function user(int $id): View
    {
        $user = self::withFacts(User::withTrashed())->findOrFail($id);
        $user->load('passKeys');

        $ips = DB::table('activity_logs')->where('user_id', $id)->whereNotNull('ip_address')
            ->selectRaw('ip_address AS ip, COUNT(*) AS events, SUM(action IN '.Sql::in(LogCatalog::LOGIN_FAILED).") AS failures,
                MAX(created_at) AS last_at, MAX(json_extract(metadata, '$.pays')) AS country")
            ->groupBy('ip_address')->orderByDesc('last_at')->limit(12)->get();
        // Même adresse : une famille, un bureau, ou plusieurs comptes d'une même personne.
        $others = DB::table('activity_logs as l')->join('users as u', 'u.id', '=', 'l.user_id')
            ->whereIn('l.ip_address', $ips->pluck('ip'))->where('l.user_id', '!=', $id)
            ->whereRaw(LogCatalog::activitySql('l'))
            ->distinct()->orderBy('u.id')->limit(40)->get(['l.ip_address', 'u.id', 'u.name'])->groupBy('ip_address');
        $logs = ActivityLog::where('user_id', $id)->orderByDesc('id')->limit(40)->get();

        // Noté après la lecture, pour ne pas apparaître dans ce qu'on affiche.
        ActivityLogService::log('admin_fiche_consultee', 'Fiche du compte #'.$id.' consultée', null, ['target_user_id' => $id]);

        return view('admin.user', [
            'user' => $user, 'ips' => $ips, 'others' => $others, 'logs' => $logs,
            'devices' => self::devices($id),
            'group' => FamilyGroup::with('owner')->withCount('members')->find($user->familyMembership?->family_group_id)
                ?? FamilyGroup::with('owner')->withCount('members')->firstWhere('owner_id', $id),
            'payments' => StripePayment::where('user_id', $id)->orderByDesc('occurred_at')->limit(10)->get(),
            'shares' => DB::table('partages_elements')->where('proprietaire_id', $id)->count()
                + DB::table('shares_coffre')->where('proprietaire_id', $id)->where('statut', 'accepte')->count(),
            'sessions' => DB::table('sessions')->where('user_id', $id)
                ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp())->count(),
            'extension' => DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', $id)->where('name', 'extension-chrome')->max('last_used_at'),
        ]);
    }

    public function families(): View
    {
        return view('admin.families', [
            'groups' => FamilyGroup::with(['owner' => fn ($q) => $q->withTrashed()->with('subscriptions')])
                ->withCount(['members', 'members as invited_count' => fn ($q) => $q->invites()])
                ->orderByDesc('id')->paginate(25),
            'toRenew' => DB::table('coffres')->whereNull('deleted_at')->where('rotation_requise', true)->pluck('id')->flip(),
        ]);
    }

    public function emails(): View
    {
        return view('admin.emails', [
            'users' => User::orderBy('name')->get(['id', 'name', 'email']),
            'subscribers' => User::whereHas('subscriptions', fn ($q) => $q->where('stripe_status', 'active'))->count(),
        ]);
    }

    /** Ce qui s'affiche dans la liste et la fiche, en une seule requête. */
    private static function withFacts(Builder $query): Builder
    {
        $factor = fn (string $type) => DB::table('mfa')->selectRaw('COUNT(*)')->whereColumn('mfa.user_id', 'users.id')->where('actif', true)->where('type', $type);

        return $query->select('users.*')->with(['subscriptions', 'familyMembership'])->addSelect([
            'last_seen_at' => DB::table('user_presence')->select('last_seen_at')->whereColumn('user_id', 'users.id'),
            'elements_count' => ElementCoffre::selectRaw('COUNT(*)')->join('coffres', 'coffres.id', '=', 'elements_coffres.coffre_id')->whereColumn('coffres.user_id', 'users.id')->whereNull('coffres.deleted_at'),
            'has_totp' => $factor('totp'),
            'has_email_mfa' => $factor('email'),
            'passkeys_count' => DB::table('passkeys')->selectRaw('COUNT(*)')->whereColumn('passkeys.user_id', 'users.id'),
            'has_vault' => DB::table('cles_user')->selectRaw('COUNT(*)')->whereColumn('cles_user.user_id', 'users.id'),
        ]);
    }

    /** Appareils vus dans le journal, regroupés par type, navigateur et système. */
    private static function devices(int $id): Collection
    {
        return DB::table('activity_logs')->where('user_id', $id)->whereNotNull('user_agent')
            ->groupBy('user_agent')->selectRaw('user_agent, COUNT(*) AS events, MAX(created_at) AS last_at')->get()
            ->map(fn ($r) => [...Device::from($r->user_agent), 'events' => (int) $r->events, 'last_at' => $r->last_at])
            ->groupBy(fn ($d) => $d['device'].$d['browser'].$d['os'])
            ->map(fn (Collection $same) => [...$same->first(), 'events' => $same->sum('events'), 'last_at' => $same->max('last_at')])
            ->sortByDesc('last_at')->take(8)->values();
    }
}
