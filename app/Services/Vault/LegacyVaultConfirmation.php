<?php

namespace App\Services\Vault;

use App\Mail\CodeCoffreAncienMail;
use App\Models\CleUser;
use App\Models\User;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Session\Session;

/**
 * Comptes créés avant la bascule zero-knowledge, sans jeton d'autorisation enregistré.
 *
 * Le serveur ne peut pas vérifier leur premier jeton : il l'enregistre tel quel. Avant de
 * remettre le matériel chiffré ou d'accepter ce jeton, il exige donc un code envoyé à
 * l'adresse du compte, en plus du mot de passe du compte.
 */
final readonly class LegacyVaultConfirmation
{
    private const string CODE = 'zk.ancien_code';

    private const string CONFIRMED = 'zk.ancien_confirme';

    private const int VALIDITY_MINUTES = 10;

    private const int MAX_ATTEMPTS = 5;

    private const int MAX_ATTEMPTS_PER_HOUR = 15;

    public function __construct(
        private Session $session,
        private Hasher $hasher,
        private RateLimiter $limiter,
        private MailDeliveryInterface $mail,
    ) {}

    public function concerns(?CleUser $keys): bool
    {
        return $keys !== null && (! is_string($keys->master_auth_hash) || $keys->master_auth_hash === '');
    }

    public function send(User $user): bool
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        if (! $this->mail->send($user->email, new CodeCoffreAncienMail($user, $code))) {
            return false;
        }
        $this->session->put(self::CODE, [
            'user' => $user->id,
            'hash' => $this->hasher->make($code),
            'expire' => now()->addMinutes(self::VALIDITY_MINUTES)->timestamp,
            'essais' => 0,
        ]);

        return true;
    }

    public function confirm(User $user, string $code): bool
    {
        $pending = $this->session->get(self::CODE);
        // Compteur par compte : ouvrir d'autres sessions ne donne pas d'essais en plus.
        $limit = 'ancien-coffre-confirmation:'.$user->id;
        if (! $this->isCurrent($pending, $user)
            || $pending['essais'] >= self::MAX_ATTEMPTS
            || $this->limiter->tooManyAttempts($limit, self::MAX_ATTEMPTS_PER_HOUR)) {
            return false;
        }
        $this->limiter->hit($limit, 3600);
        if (! $this->hasher->check($code, $pending['hash'])) {
            $this->session->put(self::CODE, [...$pending, 'essais' => $pending['essais'] + 1]);

            return false;
        }

        $this->session->forget(self::CODE);
        $this->session->put(self::CONFIRMED, [
            'user' => $user->id,
            'expire' => now()->addMinutes(self::VALIDITY_MINUTES)->timestamp,
        ]);

        return true;
    }

    public function isConfirmed(User $user): bool
    {
        return $this->isCurrent($this->session->get(self::CONFIRMED), $user);
    }

    public function forget(): void
    {
        $this->session->forget([self::CODE, self::CONFIRMED]);
    }

    private function isCurrent(mixed $state, User $user): bool
    {
        return is_array($state)
            && ($state['user'] ?? null) === $user->id
            && ($state['expire'] ?? 0) > now()->timestamp;
    }
}
