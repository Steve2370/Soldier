<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seul endroit qui coupe les accès d'un compte : sessions web, jetons de l'extension
 * et cookie « Se souvenir de moi ». Oublier l'un des trois laisserait un appareil volé
 * rouvrir le compte après un changement de mot de passe.
 */
final class AccessRevocation
{
    /** @param string|null $keepSessionId session de l'appareil qui fait la demande */
    public function revokeAll(User $user, ?string $keepSessionId = null): void
    {
        DB::transaction(function () use ($user, $keepSessionId): void {
            DB::table('sessions')->where('user_id', $user->id)
                ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
                ->delete();
            $user->tokens()->delete();
            $this->forgetRememberedDevices($user);
        });
    }

    /** Une session précise ; le cookie de rappel est commun à tous les appareils, il est donc renouvelé. */
    public function revokeSession(User $user, string $sessionId): void
    {
        DB::transaction(function () use ($user, $sessionId): void {
            DB::table('sessions')->where('id', $sessionId)->where('user_id', $user->id)->delete();
            $this->forgetRememberedDevices($user);
        });
    }

    private function forgetRememberedDevices(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }
}
