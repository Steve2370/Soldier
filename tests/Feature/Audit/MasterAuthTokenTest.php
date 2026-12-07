<?php

namespace Tests\Feature\Audit;

use App\Services\Coffre\CleManagementService;
use App\Services\Crypto\Argon2CleDerivation;
use App\Services\Crypto\MasterAuthToken;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * Préparation zero-knowledge : chaque compte reçoit un hachage du jeton
 * d'autorisation dérivé de sa clé maîtresse, que le navigateur reproduit seul
 * (resources/js/zk/account.ts, vérifié par tests/js/zk.test.ts).
 */
class MasterAuthTokenTest extends LegacySchemaAuditTestCase
{
    private function tokenFor(string $masterPassword, $keys): string
    {
        $masterKey = app(Argon2CleDerivation::class)->recalculer($masterPassword, $keys->kdf_salt, $keys->kdf_params);

        return app(MasterAuthToken::class)->fromMasterKey($masterKey);
    }

    public function test_new_accounts_store_a_verifiable_hash_never_the_token(): void
    {
        [$user] = $this->registeredUser();
        $keys = $user->clesUser()->sole();
        $token = $this->tokenFor(self::MASTER, $keys);

        self::assertNotNull($keys->master_auth_hash);
        self::assertStringNotContainsString($token, $keys->master_auth_hash);
        self::assertTrue(app(MasterAuthToken::class)->verify($keys, $token));
        self::assertFalse(app(MasterAuthToken::class)->verify($keys, $this->tokenFor('autre-master', $keys)));
    }

    public function test_existing_accounts_receive_the_hash_at_their_next_unlock(): void
    {
        [$user] = $this->registeredUser();
        $user->clesUser()->update(['master_auth_hash' => null]);

        app(CleManagementService::class)->deverouillerCles($user->fresh(), self::MASTER);

        $keys = $user->clesUser()->sole();
        self::assertTrue(app(MasterAuthToken::class)->verify($keys, $this->tokenFor(self::MASTER, $keys)));
    }

    public function test_master_password_change_replaces_the_hash(): void
    {
        [$user] = $this->registeredUser();
        app(CleManagementService::class)->changerMasterPassword($user, self::MASTER, 'nouveau-master-password');

        $keys = $user->clesUser()->sole();
        self::assertTrue(app(MasterAuthToken::class)->verify($keys, $this->tokenFor('nouveau-master-password', $keys)));
    }

    public function test_token_matches_rfc5869_hkdf_sha256(): void
    {
        $masterKey = str_repeat("\x0b", 32);
        $expected = base64_encode(hash_hmac('sha256', MasterAuthToken::INFO."\x01",
            hash_hmac('sha256', $masterKey, str_repeat("\x00", 32), true), true));

        self::assertSame($expected, app(MasterAuthToken::class)->fromMasterKey($masterKey));
    }
}
