<?php

namespace App\Services\Vault;

use App\Models\User;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Contracts\Session\Session;

/**
 * Preuve du master password pour la session web.
 *
 * Le navigateur dérive la clé maîtresse lui-même et n'envoie qu'un jeton HKDF ;
 * le serveur le compare au hachage enregistré et note seulement QUE la preuve a
 * été faite. Aucune clé n'est jamais placée en session : sans le navigateur
 * déverrouillé, cette session ne permet de lire aucun coffre.
 */
final readonly class VaultSession
{
    private const string KEY = 'zk.preuve';

    public function __construct(private Session $session, private MasterAuthToken $tokens) {}

    /** Vérifie le jeton ; en cas de succès, la session peut recevoir les données chiffrées. */
    public function prove(User $user, string $authToken): bool
    {
        $keys = $user->clesUser;
        if (! $keys || ! $this->tokens->verify($keys, $authToken)) {
            return false;
        }
        $this->grant($user);

        return true;
    }

    /** Après une création de compte : le jeton vient d'être enregistré par ce même navigateur. */
    public function grant(User $user): void
    {
        $this->session->put(self::KEY, ['user' => $user->id, 'at' => now()->timestamp]);
    }

    public function isProven(?User $user): bool
    {
        $proof = $this->session->get(self::KEY);

        return $user !== null && is_array($proof) && ($proof['user'] ?? null) === $user->id;
    }

    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }
}
