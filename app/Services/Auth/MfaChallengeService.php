<?php

namespace App\Services\Auth;

use App\Helpers\SessionHelper;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Second facteur du site. Le premier facteur (mot de passe du compte, OAuth ou
 * passkey) ne connecte PAS l'utilisateur : seul l'identifiant en attente est noté,
 * pour dix minutes. La session n'est authentifiée qu'après le code.
 */
final readonly class MfaChallengeService
{
    public function __construct(private MfaService $mfa) {}

    public function required(User $user): bool
    {
        return $user->mfa()->where('actif', true)->exists();
    }

    /** Même ordre que l'API : l'application d'authentification passe avant le courriel. */
    public function type(User $user): ?string
    {
        $types = $user->mfa()->where('actif', true)->pluck('type');

        return $types->contains('totp') ? 'totp' : ($types->contains('email') ? 'email' : null);
    }

    public function begin(User $user, bool $remember = false, string $via = 'password'): bool
    {
        $type = $this->type($user) ?? 'email';
        // Un échec d'envoi ne doit jamais laisser une session authentifiée.
        Auth::logout();
        SessionHelper::effacer();
        session()->regenerate(true);
        SessionHelper::stockerMfaPendante($user->id, $type, $remember, $via);

        try {
            if ($type === 'email') {
                $this->mfa->envoyerCodeEmail($user);
            }

            return true;
        } catch (Throwable $exception) {
            SessionHelper::effacer();
            Log::warning('Challenge MFA indisponible.', ['user_id' => $user->id, 'exception' => $exception::class]);

            return false;
        }
    }
}
