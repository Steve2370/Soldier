<?php

namespace Tests\Feature\Audit;

use App\Services\Auth\ExtensionHandoffService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * API v1 (extension 1.x) : elle déchiffrait le coffre côté serveur avec le master
 * password. Fermée par la bascule zero-knowledge ; l'extension 2.x passe par /api/v2.
 */
class ApiExtensionTest extends LegacySchemaAuditTestCase
{
    public static function legacyEndpoints(): array
    {
        return [
            'login' => ['POST', '/api/auth/login'],
            'handoff' => ['POST', '/api/auth/extension/echanger-code'],
            'profil' => ['GET', '/api/profil'],
            'oauth data' => ['GET', '/api/auth/oauth-data'],
            'services' => ['GET', '/api/services'],
        ];
    }

    #[DataProvider('legacyEndpoints')]
    public function test_v1_endpoints_are_gone_even_with_a_valid_master_password(string $method, string $uri): void
    {
        [$user] = $this->registeredUser();
        $token = $user->createToken('extension-chrome', ['read:services'])->plainTextToken;

        $this->withToken($token)->json($method, $uri, [
            'email' => $user->email, 'password' => self::PASSWORD, 'master_password' => self::MASTER,
        ])->assertStatus(410)->assertJsonPath('error', 'extension_obsolete')->assertJsonMissingPath('services');
    }

    public function test_logout_still_revokes_the_current_token(): void
    {
        [$user] = $this->registeredUser();
        $token = $user->createToken('extension-chrome', ['read:services'])->plainTextToken;

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        self::assertSame(0, $user->tokens()->count());
    }

    public function test_tokens_issued_before_the_switch_are_revoked_by_the_migration(): void
    {
        [$user] = $this->registeredUser();
        $user->createToken('extension-chrome', ['read:services']);
        $user->createToken('autre', ['read:services']);

        (require database_path('migrations/2026_12_08_000001_close_server_side_decryption.php'))->up();

        self::assertSame(['autre'], $user->tokens()->pluck('name')->all());
    }

    public function test_handoff_code_is_single_use_and_only_through_v2(): void
    {
        [$user] = $this->registeredUser();
        $code = app(ExtensionHandoffService::class)->genererCode($user);
        self::assertSame(64, strlen($code));
        $this->postJson('/api/auth/extension/echanger-code', ['code' => $code])->assertStatus(410);
        $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => $code])->assertUnprocessable();
    }

    public function test_handoff_expires_after_sixty_seconds(): void
    {
        $service = app(ExtensionHandoffService::class);
        $code = $service->genererCode($this->user());
        $this->travel(61)->seconds();
        self::assertNull($service->resoudreCode($code));
    }

    public function test_unlisted_extension_redirect_is_rejected(): void
    {
        config(['services.extension.redirect_urls' => 'https://extension.example.test/callback']);
        $this->get('/auth/google/redirect?extension_redirect=https://attacker.example.test/callback')->assertStatus(400);
        self::assertNull(session('extension_redirect'));
    }

    public function test_invalid_handoff_cannot_create_a_token(): void
    {
        $this->postJson('/api/v2/auth/extension/echanger-code', ['code' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
