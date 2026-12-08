<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Auth\UserRegistrationService;

/**
 * Historical name retained for the audit suites. No schema is added here:
 * every scenario now runs exclusively against the application's migrations.
 */
abstract class LegacySchemaAuditTestCase extends AuditTestCase
{
    /**
     * Compte créé comme par le navigateur : clés générées côté « client », seules
     * leurs versions chiffrées sont remises au serveur.
     *
     * @return array{0: User, 1: array{upload: array, kek: string, private_key: string, public_key: string, data_key: string, auth_token: string}}
     */
    protected function registeredUser(array $attributes = [], string $master = self::MASTER): array
    {
        $browser = BrowserClient::account($master);
        $user = app(UserRegistrationService::class)->inscrire([
            'name' => 'Audit User', 'email' => 'audit-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => self::PASSWORD, ...$browser['upload'],
        ]);
        $user->forceFill(array_merge(['email_verified_at' => now()], $attributes))->save();

        return [$user->fresh(), $browser];
    }
}
