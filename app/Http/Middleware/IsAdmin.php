<?php

namespace App\Http\Middleware;

use App\Helpers\SessionHelper;
use App\Services\Vault\VaultSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Administration : rôle, courriel vérifié, second facteur validé dans CETTE session
 * et master password prouvé depuis moins d'une heure. Le mot de passe du compte seul
 * (ou un cookie « Se souvenir de moi ») ne donne jamais accès à ces pages.
 */
class IsAdmin
{
    private const int PROOF_MINUTES = 60;

    public function __construct(private readonly VaultSession $vault) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user?->is_admin && $user->hasVerifiedEmail(), 403);

        if (! SessionHelper::mfaVerifie()) {
            return $this->refuse($request, route('settings'), 'mfa_required',
                'L’administration exige un second facteur : activez l’application d’authentification, ou reconnectez-vous si elle l’est déjà.');
        }
        if (! $this->vault->isProven($user, self::PROOF_MINUTES)) {
            $retour = $request->isMethod('GET') ? $request->getRequestUri() : route('admin.index', absolute: false);

            return $this->refuse($request, route('coffre.deverrouiller', ['retour' => $retour]), 'vault_locked',
                'Confirmez votre master password pour ouvrir l’administration.');
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    private function refuse(Request $request, string $url, string $error, string $message): Response
    {
        return $request->expectsJson()
            ? response()->json(['error' => $error, 'message' => $message], 403)
            : redirect($url)->with('toast', ['type' => 'warning', 'titre' => 'Confirmation requise', 'message' => $message]);
    }
}
