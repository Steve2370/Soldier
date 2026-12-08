<?php

namespace Tests\Feature;

use App\Mail\BienvenueMail;
use App\Models\Coffre;
use App\Models\User;
use App\Notifications\VerificationEmailNotification;
use App\Services\Auth\Contracts\UserRegistrationNotificationInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use phpseclib4\Crypt\RSA;
use RuntimeException;
use Tests\Support\BrowserClient;
use Tests\TestCase;

/**
 * Inscription zero-knowledge : les clés sont générées par le navigateur, le
 * serveur ne reçoit que leurs versions chiffrées et ne voit jamais le master password.
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function body(string $email): array
    {
        return [
            'name' => 'Utilisateur Test',
            'email' => $email,
            'password' => 'account-password',
            'password_confirmation' => 'account-password',
            ...BrowserClient::account('master-password-secure')['upload'],
        ];
    }

    public function test_registration_stores_exactly_the_browser_keys_and_opens_the_vault_session(): void
    {
        Mail::fake();
        Notification::fake();
        $body = $this->body('inscription@example.test');

        $this->postJson(route('inscription.post'), $body)
            ->assertCreated()->assertJsonPath('redirect', route('verification.notice'));

        $this->assertAuthenticated();
        $user = User::where('email', 'inscription@example.test')->sole();
        $keys = $user->clesUser()->sole();
        self::assertEquals($body['cles']['encrypted_kek'], $keys->encrypted_kek);
        self::assertEquals($body['cles']['encrypted_private_key'], $keys->encrypted_private_key);
        self::assertSame($body['cles']['kdf_salt'], $keys->kdf_salt);
        self::assertNotSame($body['auth_token'], $keys->master_auth_hash);
        self::assertEquals($body['coffre']['data_key_encrypted'], Coffre::where('user_id', $user->id)->sole()->data_key_encrypted);
        self::assertSame(['user' => $user->id], array_intersect_key(session('zk.preuve'), ['user' => 1]));
        Notification::assertSentTo($user, VerificationEmailNotification::class);
        Mail::assertSent(BienvenueMail::class);
    }

    public function test_the_master_password_itself_is_refused(): void
    {
        $this->postJson(route('inscription.post'), $this->body('refus@example.test') + ['master_password' => 'master-password-secure'])
            ->assertJsonValidationErrors('master_password');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_weak_or_malformed_keys_are_refused(): void
    {
        $body = $this->body('cles@example.test');
        $weak = $body;
        $weak['cles']['kdf_params']['memoire'] = 1024;
        $this->postJson(route('inscription.post'), $weak)->assertJsonValidationErrors('cles.kdf_params.memoire');
        $smallRsa = $body;
        $smallRsa['cles']['public_key'] = (string) RSA::createKey(2048)->getPublicKey();
        $this->postJson(route('inscription.post'), $smallRsa)->assertJsonValidationErrors('cles.public_key');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_storage_failure_rolls_back_the_entire_registration(): void
    {
        Coffre::creating(fn () => throw new RuntimeException('storage unavailable'));

        $this->postJson(route('inscription.post'), $this->body('rollback@example.test'))
            ->assertStatus(503)->assertJsonStructure(['errors' => ['email']]);
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'rollback@example.test']);
        $this->assertDatabaseCount('cles_user', 0);
        $this->assertDatabaseCount('coffres', 0);
    }

    public function test_email_provider_failure_does_not_turn_a_successful_registration_into_a_500(): void
    {
        $notifications = Mockery::mock(UserRegistrationNotificationInterface::class);
        $notifications->shouldReceive('envoyer')->once()->andReturnFalse();
        $this->app->instance(UserRegistrationNotificationInterface::class, $notifications);

        $this->postJson(route('inscription.post'), $this->body('email-failure@example.test'))->assertCreated();
        $this->assertAuthenticated();
        self::assertSame('warning', session('toast.type'));
    }
}
