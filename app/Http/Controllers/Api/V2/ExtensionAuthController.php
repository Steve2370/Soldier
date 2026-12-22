<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AccountEmailResolver;
use App\Services\Auth\ExtensionHandoffService;
use App\Services\Auth\MfaService;
use App\Services\Auth\VaultAccessTokens;
use App\Services\Crypto\MasterAuthToken;
use App\Services\Logs\ActivityLogService;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Connexion zero-knowledge de l'extension (et, à l'étape 3, du site).
 *
 * Le master password n'arrive jamais ici. Ordre imposé :
 *   mot de passe du compte ou OAuth → second facteur → preuve du master password → données chiffrées.
 */
final class ExtensionAuthController extends Controller
{
    public function __construct(
        private readonly AccountEmailResolver $emails,
        private readonly Hasher $hasher,
        private readonly MfaService $mfa,
        private readonly VaultAccessTokens $tokens,
        private readonly MasterAuthToken $authTokens,
        private readonly ExtensionHandoffService $handoff,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $user = $this->emails->find((string) $request->input('email'));
        // Comparaison toujours effectuée : la durée ne révèle pas si le compte existe.
        $passwordOk = $this->hasher->check((string) $request->input('password'), $user?->password ?? $this->hasher->make('soldier-absent'));
        // Les comptes Google ou GitHub ont un mot de passe aléatoire : ils passent par OAuth.
        if (! $user || ! $passwordOk || $user->oauth_provider) {
            ActivityLogService::log('connexion_echec', 'Mot de passe du compte refusé (extension)', $user?->id);

            return response()->json(['error' => 'Identifiants incorrects.'], 401);
        }

        return $this->afterFirstFactor($user);
    }

    public function echangerCode(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'size:64']]);
        $user = $this->handoff->resoudreCode((string) $request->input('code'));

        // Le parcours web a déjà exigé le second facteur avant d'émettre ce code.
        if (! $user || ! $user->hasVerifiedEmail()) {
            return response()->json(['error' => 'Code invalide ou expiré.'], 422);
        }
        if (! $user->clesUser) {
            return response()->json(['error' => 'Coffre non initialisé.'], 422);
        }

        return response()->json($this->tokens->unlockPayload($user, $this->tokens->unlock($user)));
    }

    public function mfa(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'regex:/^(?:[0-9]{6}|[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4})$/i'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $type = $this->tokens->mfaType($user);

        if ($type === null || ! $this->mfa->verifierCode($user, (string) $request->input('code'), $type)) {
            ActivityLogService::log('mfa_echec', 'Second facteur refusé (extension)', $user->id);

            return response()->json(['error' => 'Code incorrect ou expiré.'], 422);
        }

        $this->tokens->consumeCurrent($user);

        return response()->json($this->tokens->unlockPayload($user, $this->tokens->unlock($user)));
    }

    public function unlock(Request $request): JsonResponse
    {
        $request->validate(['auth_token' => ['required', 'string', 'regex:/^[A-Za-z0-9+\/]{43}=$/']]);
        /** @var User $user */
        $user = $request->user();
        $keys = $user->clesUser;

        if (! $keys) {
            return response()->json(['error' => 'Coffre non initialisé.'], 422);
        }
        if (! is_string($keys->master_auth_hash) || $keys->master_auth_hash === '') {
            return response()->json([
                'error' => 'auth_hash_missing',
                'message' => 'Connectez-vous une fois sur soldierkey.com pour activer le déverrouillage sécurisé.',
            ], 409);
        }
        if (! $this->authTokens->verify($keys, (string) $request->input('auth_token'))) {
            ActivityLogService::log('coffre_deverrouillage_echec', 'Master password incorrect (extension)', $user->id);

            return response()->json(['error' => 'master_password_incorrect', 'message' => 'Master password incorrect.'], 401);
        }

        $this->tokens->consumeCurrent($user);
        ActivityLogService::log('extension_deverrouillage', 'Coffre déverrouillé dans l’extension', $user->id);

        return response()->json([
            'token' => $this->tokens->read($user),
            'etape' => 'pret',
            'user' => $this->tokens->profile($user),
            'cles' => [
                'kdf_salt' => $keys->kdf_salt,
                'kdf_algorithme' => $keys->kdf_algorithme,
                'kdf_params' => $keys->kdf_params,
                'encrypted_kek' => $keys->encrypted_kek,
                'encrypted_private_key' => $keys->encrypted_private_key,
                'verification_master_key' => $keys->verification_master_key,
                'public_key' => $keys->public_key,
            ],
        ]);
    }

    private function afterFirstFactor(User $user): JsonResponse
    {
        if (! $user->hasVerifiedEmail()) {
            return response()->json(['error' => 'email_unverified'], 403);
        }
        if (! $user->clesUser) {
            return response()->json(['error' => 'Coffre non initialisé.'], 422);
        }

        // Le TOTP passe avant le courriel : activer une application d'authentification
        // ne doit pas pouvoir être contourné par la seule boîte courriel.
        $types = $user->mfa()->where('actif', true)->pluck('type');
        $type = $types->contains('totp') ? 'totp' : ($types->contains('email') ? 'email' : null);

        if ($type !== null) {
            if ($type === 'email') {
                try {
                    $this->mfa->envoyerCodeEmail($user);
                } catch (\Throwable) {
                    return response()->json(['error' => 'Envoi du code impossible. Réessayez plus tard.'], 503);
                }
            }

            return response()->json([
                'error' => 'mfa_required',
                'mfa_type' => $type,
                'token' => $this->tokens->mfa($user, $type),
            ], 428);
        }

        return response()->json($this->tokens->unlockPayload($user, $this->tokens->unlock($user)));
    }
}
