<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Proxy des icônes de sites : le navigateur ne parle jamais à Google directement.
 *
 * Le cache est indexé par une empreinte du domaine (HMAC avec la clé de l'application) :
 * la table de cache ne donne donc pas la liste des sites utilisés. Seules de petites
 * images matricielles sont renvoyées, d'après leur contenu et non d'après l'en-tête reçu.
 */
class FaviconController extends Controller
{
    private const int CACHE_TTL_JOURS = 14;

    private const int TAILLE_MAX = 200_000;

    /** Jamais de SVG ni de HTML : un tel fichier servi depuis notre domaine pourrait contenir un script. */
    private const array TYPES = ['image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * Format de nom de domaine valide (labels alphanumériques séparés par des
     * points) — rejette toute valeur qui ne ressemble pas à un hostname avant de
     * la transmettre, même en tant que simple paramètre de requête, à Google.
     */
    private const string REGEX_DOMAINE = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/i';

    public function afficher(Request $request): Response
    {
        $request->validate([
            'domain' => ['required', 'string', 'max:253', 'regex:' . self::REGEX_DOMAINE],
        ]);

        $domain = strtolower($request->query('domain'));
        $cleCache = 'favicon:'.hash_hmac('sha256', $domain, (string) config('app.key'));

        $image = Cache::get($cleCache);

        if (!$image) {
            $image = $this->recuperer($domain);

            if ($image) {
                Cache::put($cleCache, $image, now()->addDays(self::CACHE_TTL_JOURS));
            }
        }

        if (!$image) {
            // Échec (timeout, domaine inconnu de Google...) : ne pas mettre en
            // cache un échec, pour ne pas rester bloqué dessus si Google était
            // simplement temporairement indisponible.
            return response('', 204);
        }

        return response(base64_decode($image['body']))
            ->header('Content-Type', $image['content_type'])
            ->header('Cache-Control', 'public, max-age=' . (60 * 60 * 24 * self::CACHE_TTL_JOURS));
    }

    /**
     * @return array{body: string, content_type: string}|null
     */
    private function recuperer(string $domain): ?array
    {
        try {
            $reponse = Http::timeout(5)->withOptions(['allow_redirects' => [
                'max' => 2, 'protocols' => ['https'], 'on_redirect' => self::verifierRedirection(...),
            ]])->get('https://www.google.com/s2/favicons', [
                'domain' => $domain,
                'sz' => 128,
            ]);
        } catch (\Throwable) {
            return null;
        }

        if (!$reponse->successful()) {
            return null;
        }

        $body = $reponse->body();
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        if ($body === '' || strlen($body) > self::TAILLE_MAX || ! in_array($type, self::TYPES, true)) {
            return null;
        }

        return ['body' => base64_encode($body), 'content_type' => $type];
    }

    /** Google redirige vers gstatic.com ; toute autre destination est refusée. */
    private static function verifierRedirection(RequestInterface $request, ResponseInterface $response, UriInterface $uri): void
    {
        if (! preg_match('/(^|\.)(google|gstatic)\.com$/', $uri->getHost())) {
            throw new \RuntimeException('Redirection d’icône refusée.');
        }
    }
}
