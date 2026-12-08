<?php

namespace Tests\Support;

use App\Services\Crypto\AesEncryptionService;
use App\Services\Crypto\Argon2CleDerivation;
use App\Services\Crypto\MasterAuthToken;
use App\Services\Crypto\RsaCryptoService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Ce que fait le navigateur (resources/js/zk), reproduit en PHP pour les tests :
 * le serveur ne fait plus aucune de ces opérations. Les formats sont ceux de
 * docs/ZERO_KNOWLEDGE.md (enveloppes v1 et v2, AAD v2, RSA-OAEP-SHA256).
 */
final class BrowserClient
{
    public const string VERIFIER = 'soldier-password-manager-verificateur-v1';

    /**
     * Inscription : toutes les clés sont générées « dans le navigateur ».
     *
     * @return array{upload: array, kek: string, private_key: string, public_key: string, data_key: string, auth_token: string}
     */
    public static function account(string $masterPassword): array
    {
        ['cle' => $masterKey, 'sel' => $salt, 'parametres' => $params] = app(Argon2CleDerivation::class)->deriver($masterPassword);
        $aes = app(AesEncryptionService::class);
        $kek = random_bytes(32);
        $dataKey = random_bytes(32);
        ['cle_publique' => $public, 'cle_privee' => $private] = self::keyPair();
        $authToken = app(MasterAuthToken::class)->fromMasterKey($masterKey);

        return [
            'upload' => [
                'cles' => [
                    'kdf_salt' => $salt,
                    'kdf_algorithme' => 'argon2id',
                    'kdf_params' => $params,
                    'encrypted_kek' => $aes->encrypt($kek, $masterKey),
                    'encrypted_private_key' => $aes->encrypt($private, $kek),
                    'verification_master_key' => $aes->encrypt(self::VERIFIER, $masterKey),
                    'public_key' => $public,
                ],
                'coffre' => ['data_key_encrypted' => $aes->encrypt($dataKey, $kek)],
                'auth_token' => $authToken,
            ],
            'kek' => $kek,
            'private_key' => $private,
            'public_key' => $public,
            'data_key' => $dataKey,
            'auth_token' => $authToken,
        ];
    }

    /** Jeton d'autorisation pour un compte existant (même dérivation que le navigateur). */
    public static function authToken(string $masterPassword, string $salt, array $params): string
    {
        return app(MasterAuthToken::class)->fromMasterKey(
            app(Argon2CleDerivation::class)->recalculer($masterPassword, $salt, $params)
        );
    }

    /** Paire RSA-4096 réutilisée (sa génération coûte plusieurs secondes). */
    public static function keyPair(): array
    {
        static $pair;

        return $pair ??= app(RsaCryptoService::class)->genererPaireCles();
    }

    public static function envelopeV1(string $plaintext, string $key): array
    {
        return app(AesEncryptionService::class)->encrypt($plaintext, $key);
    }

    /** « 2.<iv>.<chiffré‖tag> » avec données associées. */
    public static function encryptV2(string $plaintext, string $key, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);

        return '2.'.base64_encode($iv).'.'.base64_encode($ciphertext.$tag);
    }

    public static function decryptV2(string $envelope, string $key, string $aad): string|false
    {
        [$version, $iv, $data] = explode('.', $envelope) + [null, null, null];
        $iv = base64_decode((string) $iv, true);
        $data = base64_decode((string) $data, true);
        if ($version !== '2' || $iv === false || $data === false || strlen($data) < 16) {
            return false;
        }

        return openssl_decrypt(substr($data, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, substr($data, -16), $aad);
    }

    /**
     * Élément v2 : clé propre, enveloppée par la clé du coffre.
     *
     * @return array{uuid: string, version_schema: int, item_key_encrypted: string, payload_encrypted: string, item_key: string}
     */
    public static function element(string $dataKey, array $content = [], ?string $uuid = null): array
    {
        $uuid ??= (string) Str::uuid();
        $itemKey = random_bytes(32);
        $content = array_merge(['label' => 'Service audit', 'url' => null, 'donnees' => [
            'identifiant' => 'audit@example.test', 'mot_de_passe' => 'vault-secret-value',
        ]], $content);

        return [
            'uuid' => $uuid,
            'version_schema' => 2,
            'item_key_encrypted' => self::encryptV2($itemKey, $dataKey, "soldier/v2/item-key/$uuid"),
            'payload_encrypted' => self::encryptV2(json_encode(['v' => 2, ...$content], JSON_THROW_ON_ERROR), $itemKey, "soldier/v2/item/$uuid"),
            'item_key' => $itemKey,
        ];
    }

    /** Ouvre un élément v2 comme le navigateur. */
    public static function open(array|object $record, string $dataKey): ?array
    {
        $record = $record instanceof Model ? $record->getAttributes() : (array) $record;
        $itemKey = self::decryptV2($record['item_key_encrypted'], $dataKey, 'soldier/v2/item-key/'.$record['uuid']);
        if ($itemKey === false) {
            return null;
        }
        $json = self::decryptV2($record['payload_encrypted'], $itemKey, 'soldier/v2/item/'.$record['uuid']);

        return $json === false ? null : json_decode($json, true);
    }

    /** Clé chiffrée pour un destinataire (RSA-OAEP-SHA256, base64). */
    public static function wrapFor(string $rawKey, string $publicKeyPem): string
    {
        return app(RsaCryptoService::class)->chiffrerAvecClePublique($rawKey, $publicKeyPem);
    }

    /** Champs d'envoi d'un élément v2 (sans la clé en clair). */
    public static function upload(array $element): array
    {
        return array_diff_key($element, ['item_key' => true]);
    }
}
