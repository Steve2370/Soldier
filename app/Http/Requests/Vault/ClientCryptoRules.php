<?php

namespace App\Http\Requests\Vault;

use Closure;

/**
 * Règles de forme des données chiffrées envoyées par le navigateur.
 *
 * Le serveur ne peut pas vérifier le contenu (il ne sait pas le déchiffrer) : il
 * vérifie seulement que chaque champ a la forme exacte attendue, pour refuser
 * les données tronquées, injectées ou affaiblies (paramètres Argon2id).
 */
final class ClientCryptoRules
{
    private const string B64 = '[A-Za-z0-9+\/]';

    public const string AUTH_TOKEN = '/^[A-Za-z0-9+\/]{43}=$/';

    public const string ENVELOPE_V2 = '/^2\.[A-Za-z0-9+\/]{16}\.[A-Za-z0-9+\/]+={0,2}$/';

    /** Enveloppe v1 { ciphertext, iv (12 o), tag (16 o) }. */
    public static function envelopeV1(string $field, int $maxCiphertext = 64): array
    {
        return [
            $field => ['required', 'array:ciphertext,iv,tag'],
            "$field.ciphertext" => ['required', 'string', 'max:'.$maxCiphertext, 'regex:/^'.self::B64.'+={0,2}$/'],
            "$field.iv" => ['required', 'string', 'regex:/^'.self::B64.'{16}$/'],
            "$field.tag" => ['required', 'string', 'regex:/^'.self::B64.'{22}==$/'],
        ];
    }

    /** Matériel complet d'un compte, généré par le navigateur (createAccount). */
    public static function accountKeys(string $prefix = 'cles'): array
    {
        return [
            $prefix => ['required', 'array'],
            "$prefix.kdf_salt" => ['required', 'string', 'regex:/^[0-9a-f]{32}$/'],
            "$prefix.kdf_algorithme" => ['required', 'in:argon2id'],
            "$prefix.kdf_params" => ['required', 'array:algorithme,version,memoire,iterations,longueur'],
            "$prefix.kdf_params.algorithme" => ['required', 'in:argon2id'],
            "$prefix.kdf_params.version" => ['required', 'in:1.3'],
            // Mêmes bornes qu'Argon2CleDerivation et validateKdfParams() côté navigateur.
            "$prefix.kdf_params.memoire" => ['required', 'integer', 'min:67108864', 'max:268435456', 'multiple_of:1024'],
            "$prefix.kdf_params.iterations" => ['required', 'integer', 'min:2', 'max:10'],
            "$prefix.kdf_params.longueur" => ['required', 'integer', 'in:32'],
            ...self::envelopeV1("$prefix.encrypted_kek", 44),
            ...self::envelopeV1("$prefix.encrypted_private_key", 6000),
            ...self::envelopeV1("$prefix.verification_master_key", 64),
            "$prefix.public_key" => ['required', 'string', 'max:2000', self::rsaPublicKey()],
        ];
    }

    public static function authToken(string $field = 'auth_token'): array
    {
        return [$field => ['required', 'string', 'regex:'.self::AUTH_TOKEN]];
    }

    /** Clé RSA publique SPKI d'au moins 4096 bits. */
    public static function rsaPublicKey(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $key = is_string($value) && str_starts_with(trim($value), '-----BEGIN PUBLIC KEY-----')
                ? openssl_pkey_get_public($value) : false;
            $details = $key ? openssl_pkey_get_details($key) : false;
            if (! $details || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || ($details['bits'] ?? 0) < 4096) {
                $fail('Clé publique RSA-4096 invalide.');
            }
        };
    }

    public static function envelopeV2(string $field, int $max): array
    {
        return [$field => ['required', 'string', 'max:'.$max, 'regex:'.self::ENVELOPE_V2]];
    }
}
