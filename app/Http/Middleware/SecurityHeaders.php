<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité, dont la CSP : elle empêche d'exécuter du JavaScript injecté dans
 * une page, qui pourrait sinon lire le coffre déchiffré dans le navigateur.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->policy($nonce));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // Derrière un proxy qui termine le TLS, la requête peut sembler être en http.
        if ($request->isSecure() || str_starts_with((string) config('app.url'), 'https://')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        // « npm run dev » sert les fichiers depuis un autre port (jamais actif en production).
        $dev = Vite::isRunningHot() ? ' '.rtrim((string) file_get_contents(Vite::hotFile())) : '';
        $ws = $dev === '' ? '' : $dev.' '.preg_replace('/^ http/', 'ws', $dev);

        return implode('; ', [
            "default-src 'self'",
            // wasm-unsafe-eval : Argon2id est compilé en WebAssembly. Aucun script dans la page, aucun eval.
            "script-src 'self' 'wasm-unsafe-eval'".$dev,
            "style-src 'self' 'nonce-{$nonce}'".($dev === '' ? '' : " 'unsafe-inline'".$dev),
            // Attributs style des vues : de la présentation seulement, aucun code.
            "style-src-attr 'unsafe-inline'",
            "img-src 'self' data: blob: https://*.googleusercontent.com https://avatars.githubusercontent.com".$dev,
            "font-src 'self'".$dev,
            "media-src 'self'",
            "connect-src 'self'".$ws,
            "object-src 'none'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
            'form-action '.implode(' ', $this->formTargets()),
        ]);
    }

    /** Un formulaire peut finir, par redirection, chez Stripe ou sur la page de retour de l'extension. */
    private function formTargets(): array
    {
        $extension = array_map(function (string $url): ?string {
            $parts = parse_url(trim($url));

            return isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'] : null;
        }, explode(',', (string) config('services.extension.redirect_urls')));

        return ["'self'", 'https://checkout.stripe.com', 'https://billing.stripe.com', ...array_unique(array_filter($extension))];
    }
}
