<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\Insights\LogCatalog;
use App\Services\Insights\Sql;
use App\Services\Logs\ActivityLogService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Journal d'activité : recherche, filtres et export CSV. */
final class JournalController extends Controller
{
    public function index(Request $request): View
    {
        return view('admin.logs', [
            'logs' => $this->query($request)->with('user')->orderByDesc('id')->paginate(50)->withQueryString(),
            'filters' => self::filters($request),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $logs = $this->query($request)->with('user');
        ActivityLogService::log('admin_export_journal', 'Journal exporté en CSV');

        return response()->streamDownload(function () use ($logs): void {
            echo "Date,Utilisateur,Email,Action,Description,IP,User Agent\n";
            foreach ($logs->lazyByIdDesc(500) as $log) {
                echo implode(',', [
                    $log->created_at,
                    self::csvCell($log->user->name ?? 'Supprimé'),
                    self::csvCell($log->user->email ?? ''),
                    self::csvCell($log->action),
                    self::csvCell($log->description),
                    self::csvCell($log->ip_address),
                    self::csvCell($log->user_agent),
                ])."\n";
            }
        }, 'soldier-logs-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function query(Request $request): Builder
    {
        $f = self::filters($request);
        $query = ActivityLog::query();

        if (isset(LogCatalog::CATEGORIES[$f['categorie']])) {
            $query->whereIn('action', LogCatalog::actionsOf($f['categorie']));
        }
        if (ctype_digit($f['user_id'])) {
            $query->where('user_id', (int) $f['user_id']);
        }
        if ($from = self::day($f['date_from'])) {
            $query->where('created_at', '>=', $from->utc());
        }
        if ($to = self::day($f['date_to'])) {
            $query->where('created_at', '<', $to->addDay()->utc());
        }
        if ($f['q'] !== '') {
            $like = '%'.addcslashes($f['q'], '%_\\').'%';
            $query->where(fn (Builder $w) => $w->whereRaw("ip_address LIKE ? ESCAPE '\\'", [$like])
                ->orWhereRaw("description LIKE ? ESCAPE '\\'", [$like])
                ->orWhereHas('user', fn (Builder $u) => $u->whereRaw("(name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\')", [$like, $like])));
        }

        return $query;
    }

    /** @return array<string, string> « ?x[]=… » (un tableau) compte comme absent */
    private static function filters(Request $request): array
    {
        return collect(['q', 'categorie', 'user_id', 'date_from', 'date_to'])->mapWithKeys(function (string $name) use ($request) {
            $value = $request->query($name);

            return [$name => is_string($value) ? mb_substr(trim($value), 0, 100) : ''];
        })->all();
    }

    private static function day(string $value): ?CarbonImmutable
    {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? CarbonImmutable::parse($value, Sql::timezone()) : null;
    }

    /** Guillemets doublés, et formules neutralisées : un nom « =HYPERLINK(…) » serait exécuté par Excel. */
    private static function csvCell(?string $value): string
    {
        $value = (string) $value;
        if (preg_match('/^\s*[=+\-@\t\r]/', $value)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
