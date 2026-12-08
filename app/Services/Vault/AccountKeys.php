<?php

namespace App\Services\Vault;

use App\Models\CleUser;
use App\Models\Coffre;
use App\Models\User;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enregistre le matériel de clés produit par le navigateur.
 *
 * Le serveur ne reçoit que des enveloppes chiffrées, la clé publique et un jeton
 * d'autorisation (dont il ne garde qu'un hachage bcrypt) : il ne voit jamais le
 * master password, la clé maîtresse, la KEK, la clé privée ni les clés de coffre.
 */
final readonly class AccountKeys
{
    public const string FIRST_VAULT_NAME = 'Mon coffre';

    public const string FIRST_VAULT_COLOR = '#217eaa';

    public function __construct(private MasterAuthToken $tokens) {}

    /** Matériel chiffré renvoyé au navigateur une fois le master password prouvé. */
    public function material(CleUser $keys): array
    {
        return [
            'kdf_salt' => $keys->kdf_salt,
            'kdf_algorithme' => $keys->kdf_algorithme,
            'kdf_params' => $keys->kdf_params,
            'encrypted_kek' => $keys->encrypted_kek,
            'encrypted_private_key' => $keys->encrypted_private_key,
            'verification_master_key' => $keys->verification_master_key,
            'public_key' => $keys->public_key,
        ];
    }

    /**
     * Clés du compte et premier coffre, dans la même transaction que l'appelant.
     *
     * @param  array  $keys  validées par ClientCryptoRules::accountKeys()
     * @param  array  $firstVaultKey  enveloppe v1 de la clé du premier coffre (par la KEK)
     */
    public function initialize(User $user, array $keys, array $firstVaultKey, string $authToken): CleUser
    {
        return DB::transaction(function () use ($user, $keys, $firstVaultKey, $authToken): CleUser {
            if (CleUser::where('user_id', $user->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['cles' => 'Ce compte possède déjà un coffre.']);
            }
            $cles = CleUser::create([
                'user_id' => $user->id,
                'kdf_salt' => $keys['kdf_salt'],
                'kdf_algorithme' => 'argon2id',
                'kdf_params' => $this->kdfParams($keys['kdf_params']),
                'encrypted_kek' => $this->envelope($keys['encrypted_kek']),
                'public_key' => trim($keys['public_key'])."\n",
                'encrypted_private_key' => $this->envelope($keys['encrypted_private_key']),
                'verification_master_key' => $this->envelope($keys['verification_master_key']),
                'master_auth_hash' => $this->tokens->hash($authToken),
                'version_schema' => 1,
            ]);
            if (! $user->coffres()->exists()) {
                Coffre::create([
                    'user_id' => $user->id,
                    'nom' => self::FIRST_VAULT_NAME,
                    'couleur' => self::FIRST_VAULT_COLOR,
                    'data_key_encrypted' => $this->envelope($firstVaultKey),
                ]);
            }

            return $cles;
        });
    }

    /**
     * Nouveau master password : nouvelle KEK, clé privée et clés de TOUS les coffres
     * possédés rechiffrées. Refusé si une seule clé de coffre manque, sinon un coffre
     * deviendrait illisible.
     *
     * @param  array<int, array{id: int, data_key_encrypted: array}>  $vaults
     */
    public function replace(User $user, array $keys, array $vaults, string $newAuthToken): void
    {
        DB::transaction(function () use ($user, $keys, $vaults, $newAuthToken): void {
            $cles = CleUser::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $owned = Coffre::where('user_id', $user->id)->lockForUpdate()->pluck('id')->sort()->values()->all();
            $sent = collect($vaults)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($owned !== $sent) {
                throw ValidationException::withMessages(['coffres' => 'Chaque coffre doit être rechiffré avec la nouvelle clé.']);
            }
            foreach ($vaults as $vault) {
                Coffre::whereKey((int) $vault['id'])->update([
                    'data_key_encrypted' => json_encode($this->envelope($vault['data_key_encrypted']), JSON_THROW_ON_ERROR),
                ]);
            }
            $cles->forceFill([
                'kdf_salt' => $keys['kdf_salt'],
                'kdf_algorithme' => 'argon2id',
                'kdf_params' => $this->kdfParams($keys['kdf_params']),
                'encrypted_kek' => $this->envelope($keys['encrypted_kek']),
                'encrypted_private_key' => $this->envelope($keys['encrypted_private_key']),
                'verification_master_key' => $this->envelope($keys['verification_master_key']),
                'master_auth_hash' => $this->tokens->hash($newAuthToken),
            ])->save();
        });
    }

    /** Premier jeton d'un compte créé avant la bascule (aucun hachage encore enregistré). */
    public function claimAuthHash(CleUser $keys, string $authToken): bool
    {
        return CleUser::whereKey($keys->id)
            ->where(fn ($q) => $q->whereNull('master_auth_hash')->orWhere('master_auth_hash', ''))
            ->update(['master_auth_hash' => $this->tokens->hash($authToken)]) === 1;
    }

    private function envelope(array $envelope): array
    {
        return ['ciphertext' => $envelope['ciphertext'], 'iv' => $envelope['iv'], 'tag' => $envelope['tag']];
    }

    private function kdfParams(array $params): array
    {
        return [
            'algorithme' => 'argon2id',
            'version' => '1.3',
            'memoire' => (int) $params['memoire'],
            'iterations' => (int) $params['iterations'],
            'longueur' => 32,
        ];
    }
}
