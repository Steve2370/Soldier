<?php

namespace App\Services\Crypto;

use App\Models\CleUser;
use Illuminate\Contracts\Hashing\Hasher;

/**
 * Jeton d'autorisation dérivé de la clé maîtresse : HKDF-SHA256(MK, info « soldier/v2/auth »).
 *
 * Le navigateur le calcule après déverrouillage et le présente pour les
 * opérations sensibles (changement de master password, désactivation du MFA,
 * suppression du compte). Le serveur n'en garde qu'un hachage bcrypt : il vérifie
 * que l'utilisateur connaît son master password sans jamais le recevoir.
 *
 * Doit rester identique à deriveAuthToken() dans resources/js/zk/account.ts.
 */
final readonly class MasterAuthToken
{
    public const string INFO = 'soldier/v2/auth';

    public function __construct(private Hasher $hasher) {}

    public function fromMasterKey(string $masterKey): string
    {
        return base64_encode(hash_hkdf('sha256', $masterKey, 32, self::INFO, ''));
    }

    public function hash(string $token): string
    {
        return $this->hasher->make($token);
    }

    public function verify(CleUser $keys, string $token): bool
    {
        return is_string($keys->master_auth_hash)
            && $keys->master_auth_hash !== ''
            && $this->hasher->check($token, $keys->master_auth_hash);
    }
}
