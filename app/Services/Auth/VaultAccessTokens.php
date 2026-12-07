<?php

namespace App\Services\Auth;

use App\Models\User;

/**
 * Jetons de l'API v2, en trois paliers :
 *
 *  1. auth:mfa      — mot de passe correct, second facteur attendu (10 min) ;
 *  2. vault:unlock  — session ouverte, mais aucune donnée chiffrée remise (10 min) ;
 *  3. read:services — preuve du master password faite : clés et coffres chiffrés.
 *
 * Le palier 3 n'est jamais atteint avec le seul mot de passe du compte : le
 * serveur ne remet les données chiffrées qu'à qui prouve connaître le master
 * password (MasterAuthToken), sans jamais le recevoir.
 */
final class VaultAccessTokens
{
    public const string MFA = 'auth:mfa';

    public const string UNLOCK = 'vault:unlock';

    public const string READ = 'read:services';

    private const int STEP_MINUTES = 10;

    public function mfa(User $user, string $type): string
    {
        return $user->createToken('extension-mfa:'.$type, [self::MFA], now()->addMinutes(self::STEP_MINUTES))->plainTextToken;
    }

    /** Type de second facteur attendu, porté par le nom du jeton MFA. */
    public function mfaType(User $user): ?string
    {
        $name = (string) $user->currentAccessToken()?->name;

        return match ($name) {
            'extension-mfa:email' => 'email',
            'extension-mfa:totp' => 'totp',
            default => null,
        };
    }

    public function unlock(User $user): string
    {
        return $user->createToken('extension-unlock', [self::UNLOCK], now()->addMinutes(self::STEP_MINUTES))->plainTextToken;
    }

    public function read(User $user): string
    {
        return $user->createToken('extension-chrome', [self::READ])->plainTextToken;
    }

    /** Un palier franchi n'est plus réutilisable. */
    public function consumeCurrent(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /** Ce qu'il faut pour dériver la clé maîtresse : jamais une donnée chiffrée. */
    public function unlockPayload(User $user, string $token): array
    {
        return [
            'token' => $token,
            'etape' => 'deverrouillage',
            'user' => $this->profile($user),
            'kdf' => [
                'sel' => $user->clesUser->kdf_salt,
                'algorithme' => $user->clesUser->kdf_algorithme,
                'params' => $user->clesUser->kdf_params,
            ],
        ];
    }

    public function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->avatar ? url(\Storage::url($user->avatar)) : null,
            'avatar_url' => $user->avatar_url ?: null,
        ];
    }
}
