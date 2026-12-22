<?php

namespace App\Http\Middleware;

use App\Services\Insights\Device;
use App\Services\Insights\GeoIp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mesure d'audience du site, sans cookie et sans garder d'IP. Une page affichée = une ligne
 * de site_visits, écrite après l'envoi de la réponse (terminate).
 *
 * Le « visiteur » est une empreinte de (IP + navigateur + sel du jour). Le sel est remplacé
 * chaque jour au même endroit : une fois perdu, personne ne peut remonter à l'IP ni suivre
 * quelqu'un d'un jour à l'autre. Une visite = les pages vues sans pause de plus de 30 minutes.
 *
 * Hors statistiques : robots, administrateurs, « Do Not Track » / GPC, préchargements, erreurs.
 * Note aussi le dernier passage des comptes connectés (user_presence), au plus une fois par minute.
 */
final class RecordSiteVisit
{
    private const int SESSION_GAP_MINUTES = 30;

    public function __construct(private readonly GeoIp $geo) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->touchPresence($request);
            if ($this->countable($request, $response)) {
                $this->record($request);
            }
        } catch (\Throwable $e) {
            Log::warning('Mesure d’audience indisponible.', ['exception' => $e::class]);
        }
    }

    private function touchPresence(Request $request): void
    {
        $id = $request->user()?->id;
        if (! $id) {
            return;
        }
        $seen = DB::table('user_presence')->where('user_id', $id)->value('last_seen_at');
        if ($seen !== null && $seen > now()->subMinute()->format('Y-m-d H:i:s')) {
            return;
        }
        // Le compte vient peut-être d'être supprimé par cette même requête.
        if (DB::table('users')->where('id', $id)->whereNull('deleted_at')->exists()) {
            DB::table('user_presence')->upsert([['user_id' => $id, 'last_seen_at' => now()]], ['user_id'], ['last_seen_at']);
        }
    }

    private function countable(Request $request, Response $response): bool
    {
        $uri = $request->route()?->uri();

        return $request->isMethod('GET')
            && $response->getStatusCode() === 200
            && $uri !== null && $uri !== 'up' && ! str_starts_with($uri, 'admin')
            // Les données du coffre (JSON) et les icônes ne sont pas des pages vues.
            && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            && $request->header('Purpose') !== 'prefetch'
            && ! str_contains((string) $request->header('Sec-Purpose'), 'prefetch')
            && $request->header('DNT') !== '1' && $request->header('Sec-GPC') !== '1'
            && ! Device::isBot($request->userAgent())
            && ! $request->user()?->is_admin;
    }

    private function record(Request $request): void
    {
        $ua = (string) $request->userAgent();
        $visitor = substr(hash('sha256', self::salt().'|'.$this->geo->visitorIp($request).'|'.$ua), 0, 16);

        $previous = DB::table('site_visits')
            ->where('visitor', $visitor)
            ->where('created_at', '>=', now()->subMinutes(self::SESSION_GAP_MINUTES))
            ->orderByDesc('id')->first(['session', 'source', 'referrer']);

        // Pages suivantes d'une même visite : la provenance reste celle de l'arrivée.
        [$referrer, $source] = $previous ? [$previous->referrer, $previous->source] : self::origin($request);

        DB::table('site_visits')->insert([
            'visitor' => $visitor,
            'session' => $previous->session ?? bin2hex(random_bytes(8)),
            // Le modèle de la route, jamais l'adresse réelle : « invitation/{token} » ne garde pas le jeton.
            'path' => mb_substr('/'.ltrim((string) $request->route()->uri(), '/'), 0, 255),
            'referrer' => $referrer,
            'source' => $source,
            'country' => $this->geo->country($request),
            ...Device::from($ua),
            'is_member' => $request->user() !== null,
            'created_at' => now(),
        ]);
    }

    /** Une seule clé, réécrite chaque jour : garder les anciens sels permettrait de relier les jours entre eux. */
    private static function salt(): string
    {
        $day = now()->toDateString();
        $stored = Cache::get('insights:sel');
        if (is_array($stored) && ($stored['jour'] ?? null) === $day) {
            return $stored['sel'];
        }
        $salt = bin2hex(random_bytes(16));
        Cache::put('insights:sel', ['jour' => $day, 'sel' => $salt], now()->addDay());

        return $salt;
    }

    /** @return array{0: ?string, 1: string} [site d'où l'on vient, type de provenance] */
    private static function origin(Request $request): array
    {
        $utm = $request->query('utm_source');
        if (is_string($utm) && preg_match('/^[\w.-]{1,30}$/', $utm)) {
            return [null, 'campagne:'.mb_strtolower($utm)];
        }

        $host = self::host((string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST));
        if ($host === '' || $host === self::host($request->getHost())) {
            return [null, 'direct'];
        }

        $source = match (true) {
            (bool) preg_match('/mail\.|outlook\.|gmail/', $host) => 'courriel',
            $host === 'chromewebstore.google.com' => 'chrome',
            $host === 'github.com' => 'github',
            (bool) preg_match('/(^|\.)(google|bing|duckduckgo|yahoo|ecosia|qwant|brave)\./', $host) => 'recherche',
            (bool) preg_match('/(^|\.)(facebook|fb|instagram|t\.co|x\.com|twitter|linkedin|reddit|tiktok|youtube|pinterest|threads)\b/', $host) => 'reseaux',
            default => 'site',
        };

        return [mb_substr($host, 0, 120), $source];
    }

    private static function host(string $host): string
    {
        return (string) preg_replace('/^www\./', '', mb_strtolower($host));
    }
}
