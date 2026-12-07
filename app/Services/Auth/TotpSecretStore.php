<?php

namespace App\Services\Auth;

use App\Exceptions\DecryptionException;
use App\Models\Mfa;
use App\Services\Crypto\Contracts\EncryptionServiceInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;

/**
 * Garde le secret TOTP chiffré avec la clé d'application (APP_KEY).
 *
 * Auparavant chiffré avec la KEK, il exigeait le master password côté serveur
 * pour vérifier un code. En zero-knowledge, le serveur vérifie le second facteur
 * AVANT tout déverrouillage : il doit donc pouvoir lire ce secret seul.
 * Un ancien secret chiffré avec la KEK est migré à la première vérification
 * réussie, tant que la KEK transite encore par le serveur.
 */
final readonly class TotpSecretStore
{
    public function __construct(
        private StringEncrypter $encrypter,
        private EncryptionServiceInterface $legacyEncryption,
    ) {}

    public function seal(string $secret): string
    {
        return $this->encrypter->encryptString($secret);
    }

    /** Le secret en clair, ou null s'il est illisible ou s'il exige une KEK absente. */
    public function reveal(Mfa $mfa, ?string $legacyKek = null): ?string
    {
        if (is_string($mfa->totp_secret_serveur) && $mfa->totp_secret_serveur !== '') {
            try {
                return $this->encrypter->decryptString($mfa->totp_secret_serveur);
            } catch (DecryptException) {
                return null;
            }
        }

        return $this->revealLegacy($mfa, $legacyKek);
    }

    private function revealLegacy(Mfa $mfa, ?string $kek): ?string
    {
        if (! is_string($mfa->totp_secret_chiffre) || $kek === null) {
            return null;
        }
        $envelope = json_decode($mfa->totp_secret_chiffre, true);
        if (! is_array($envelope) || ! isset($envelope['ciphertext'], $envelope['iv'], $envelope['tag'])) {
            return null;
        }

        try {
            $secret = $this->legacyEncryption->decrypt($envelope['ciphertext'], $kek, $envelope['iv'], $envelope['tag']);
        } catch (DecryptionException|\InvalidArgumentException) {
            return null;
        }

        $mfa->forceFill(['totp_secret_serveur' => $this->seal($secret), 'totp_secret_chiffre' => null])->save();

        return $secret;
    }
}
