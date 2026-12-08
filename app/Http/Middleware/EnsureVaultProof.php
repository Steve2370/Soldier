<?php

namespace App\Http\Middleware;

use App\Helpers\SessionHelper;
use App\Services\Vault\VaultSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages et données du coffre : uniquement après la preuve du master password
 * (VaultSession). Les réponses ne sont jamais mises en cache.
 */
final class EnsureVaultProof
{
    public function __construct(private readonly VaultSession $vault) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Un second facteur en attente ne doit jamais coexister avec un coffre ouvert.
        if (! $this->vault->isProven($request->user()) || SessionHelper::obtenirMfaUserIdPending() !== null) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'vault_locked', 'message' => 'Coffre verrouillé.'], 423);
            }

            return redirect()->route('coffre.deverrouiller', ['retour' => $request->getRequestUri()]);
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
