<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class AccountEmailResolver
{
    public function find(string $email): ?User
    {
        // Also supports historical mixed-case addresses. Ambiguous legacy
        // duplicates fail closed instead of selecting an arbitrary account.
        $users = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();

        return $users->count() === 1 ? $users->first() : null;
    }

    /**
     * Fait toujours un seul calcul bcrypt, même sans compte : la durée de la réponse ne
     * révèle pas quelles adresses sont inscrites.
     */
    public function passwordMatches(?User $user, string $password): bool
    {
        $hash = $user?->password ?? Cache::rememberForever('connexion.hachage-absent', fn () => Hash::make(Str::random(40)));

        return Hash::check($password, $hash) && $user !== null;
    }
}
