<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Libère une adresse occupée par un compte jamais vérifié et VIDE, pour que son vrai
 * propriétaire puisse s'inscrire. Un compte qui contient un élément, un abonnement ou un
 * privilège n'est jamais touché.
 */
final class UnverifiedAccountRelease
{
    /** Laisse à la personne qui vient de s'inscrire le temps d'ouvrir son courriel. */
    private const int GRACE_HOURS = 24;

    public function isReleasable(string $email): bool
    {
        $user = $this->abandoned($email);

        return $user !== null && $user->created_at?->lte(now()->subHours(self::GRACE_HOURS));
    }

    public function release(string $email): void
    {
        if ($this->isReleasable($email)) {
            $this->purge($this->abandoned($email));
        }
    }

    /** Adresse prouvée par Google ou GitHub : aucun délai à respecter. */
    public function releaseForProvenOwner(string $email): void
    {
        if ($user = $this->abandoned($email)) {
            $this->purge($user);
        }
    }

    private function abandoned(string $email): ?User
    {
        $users = User::withTrashed()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();
        $user = $users->count() === 1 ? $users->first() : null;

        return $user && ! $user->trashed() && ! $user->hasVerifiedEmail() && ! $user->is_admin
            && $user->oauth_provider === null && $user->family_granted_at === null && $user->stripe_id === null
            && ! $user->subscriptions()->exists()
            && ! $user->coffres()->whereHas('elements', fn ($q) => $q->withTrashed())->exists()
            ? $user : null;
    }

    private function purge(User $user): void
    {
        DB::transaction(function () use ($user): void {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
            // Clés et coffre vide suivent par les clés étrangères.
            $user->forceDelete();
        });
    }
}
