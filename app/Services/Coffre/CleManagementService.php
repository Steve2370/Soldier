<?php

namespace App\Services\Coffre;

use App\Exceptions\InvalidMasterPasswordException;
use App\Exceptions\UninitializedKeysException;
use App\Models\CleUser;
use App\Models\User;
use App\Services\Crypto\Contracts\CleDerivationInterface;
use App\Services\Crypto\Contracts\CryptoAsymmetricInterface;
use App\Services\Crypto\Contracts\EncryptionServiceInterface;
use App\Services\Crypto\MasterAuthToken;

readonly class CleManagementService
{
    public function __construct(
        private EncryptionServiceInterface $encryption,
        private CleDerivationInterface $cleDerivation,
        private CryptoAsymmetricInterface $asymmetric,
        private MasterAuthToken $authTokens,
    ) {}

    /**
     * @throws \SodiumException
     */
    public function initialiserClesUser(User $user, string $masterPassword): CleUser
    {
        [
            'cle' => $masterCle,
            'sel' => $salt,
            'parametres' => $parametres,
        ] = $this->cleDerivation->deriver($masterPassword);

        $kek = $this->encryption->genererCle(32);
        $kekChiffree = $this->encryption->encrypt($kek, $masterCle);

        [
            'cle_publique' => $clePublique,
            'cle_privee' => $clePrivee,
        ] = $this->asymmetric->genererPaireCles();

        $clePriveeChiffree = $this->encryption->encrypt($clePrivee, $kek);
        $verification = $this->creerVerification($masterCle);
        $authHash = $this->authTokens->hash($this->authTokens->fromMasterKey($masterCle));

        sodium_memzero($masterCle);
        sodium_memzero($kek);
        sodium_memzero($clePrivee);

        return CleUser::create([
            'user_id' => $user->id,
            'kdf_salt' => $salt,
            'kdf_algorithme' => 'argon2id',
            'kdf_params' => $parametres,
            'encrypted_kek' => $kekChiffree,
            'public_key' => $clePublique,
            'encrypted_private_key' => $clePriveeChiffree,
            'verification_master_key' => $verification,
            'master_auth_hash' => $authHash,
            'version_schema' => 1,
        ]);
    }

    /**
     * @throws \SodiumException
     */
    public function deverouillerCles(User $user, string $masterPassword): array
    {
        $cleUser = $user->clesUser;

        if (!$cleUser) {
            throw new UninitializedKeysException($user->id);
        }

        $masterCle = $this->cleDerivation->recalculer(
            $masterPassword,
            $cleUser->kdf_salt,
            $cleUser->kdf_params
        );

        if (!$this->verifierMasterKey($masterCle, $cleUser->verification_master_key)) {
            sodium_memzero($masterCle);
            throw new InvalidMasterPasswordException();
        }

        // Prépare la bascule zero-knowledge : chaque compte qui se connecte reçoit
        // son hachage d'autorisation, que le navigateur saura reproduire seul.
        if (! is_string($cleUser->master_auth_hash) || $cleUser->master_auth_hash === '') {
            $cleUser->forceFill([
                'master_auth_hash' => $this->authTokens->hash($this->authTokens->fromMasterKey($masterCle)),
            ])->save();
        }

        $kek = $this->encryption->decrypt(
            $cleUser->encrypted_kek['ciphertext'],
            $masterCle,
            $cleUser->encrypted_kek['iv'],
            $cleUser->encrypted_kek['tag'],
        );

        $clePrivee = $this->encryption->decrypt(
            $cleUser->encrypted_private_key['ciphertext'],
            $kek,
            $cleUser->encrypted_private_key['iv'],
            $cleUser->encrypted_private_key['tag'],
        );

        sodium_memzero($masterCle);

        return [
            'kek' => $kek,
            'cle_privee' => $clePrivee,
        ];
    }

    public function genererDataKeyCoffre(string $kek): array
    {
        $dataKey = $this->encryption->genererCle(32);
        $dataKeyChiffree = $this->encryption->encrypt($dataKey, $kek);

        return [
            'data_key' => $dataKey,
            'data_key_encrypted' => $dataKeyChiffree,
        ];
    }

    public function dechiffrerDataKeyCoffre(array $dataKeyChiffree, string $kek): string
    {
        return $this->encryption->decrypt(
            $dataKeyChiffree['ciphertext'],
            $kek,
            $dataKeyChiffree['iv'],
            $dataKeyChiffree['tag'],
        );
    }

    public function dechiffrerDataKeyCoffrePartage(
        string $dataKeyChiffreeDestinataire,
        string $clePrivee
    ): string {
        return $this->asymmetric->decrypterAvecClePrivee(
            $dataKeyChiffreeDestinataire,
            $clePrivee
        );
    }

    /**
     * @throws \Throwable
     * @throws \SodiumException
     */
    public function changerMasterPassword(
        User $user,
        string $ancienMotDePasse,
        string $nouveauMotDePasse,
    ): void {
        $cles = $this->deverouillerCles($user, $ancienMotDePasse);

        [
            'cle' => $nouvelleMasterCle,
            'sel' => $nouveauSalt,
            'parametres' => $nouveauxParametres,
        ] = $this->cleDerivation->deriver($nouveauMotDePasse);

        $nouvelleKekChiffree = $this->encryption->encrypt($cles['kek'], $nouvelleMasterCle);
        $nouvelleVerification = $this->creerVerification($nouvelleMasterCle);
        $nouveauHachage = $this->authTokens->hash($this->authTokens->fromMasterKey($nouvelleMasterCle));

        \DB::transaction(function () use (
            $user,
            $nouveauSalt,
            $nouveauxParametres,
            $nouvelleKekChiffree,
            $nouvelleVerification,
            $nouveauHachage,
        ) {
            $user->clesUser->update([
                'kdf_salt' => $nouveauSalt,
                'kdf_params' => $nouveauxParametres,
                'encrypted_kek' => $nouvelleKekChiffree,
                'verification_master_key' => $nouvelleVerification,
                'master_auth_hash' => $nouveauHachage,
            ]);
        });

        sodium_memzero($cles['kek']);
        sodium_memzero($nouvelleMasterCle);
    }

    private function creerVerification(string $masterCle): array
    {
        return $this->encryption->encrypt(
            'soldier-password-manager-verificateur-v1',
            $masterCle,
        );
    }

    /**
     * Vérifie que la clé maîtresse dérivée correspond bien au vérificateur stocké.
     *
     * Ne journalise jamais la clé, le mot de passe ni aucun matériel cryptographique :
     * un échec de déchiffrement ici est un mot de passe maître incorrect, pas une
     * anomalie système — voir InvalidMasterPasswordException chez l'appelant.
     */
    private function verifierMasterKey(string $masterCle, array $verification): bool
    {
        try {
            $texte = $this->encryption->decrypt(
                $verification['ciphertext'],
                $masterCle,
                $verification['iv'],
                $verification['tag'],
            );

            return hash_equals(
                'soldier-password-manager-verificateur-v1',
                $texte,
            );
        } catch (\Throwable) {
            return false;
        }
    }
}
