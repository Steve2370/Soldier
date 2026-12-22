<?php

namespace App\Services\Auth;

use App\Mail\MotDePasseChangeMail;
use App\Mail\MotDePasseOublieMail;
use App\Models\User;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Vault\LegacyVaultConfirmation;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

/**
 * Mot de passe du COMPTE oublié. Le coffre n'est pas concerné : il reste chiffré par le
 * master password, que personne ne peut réinitialiser.
 *
 * Le lien ne connecte jamais : il permet seulement de choisir un nouveau mot de passe. La
 * connexion se refait ensuite normalement, second facteur compris.
 */
final readonly class AccountPasswordReset
{
    /** Une personne malveillante ne doit pas pouvoir remplir la boîte de quelqu'un. */
    private const int MAX_MAILS_PER_HOUR = 5;

    public function __construct(
        private AccountEmailResolver $emails,
        private MailDeliveryInterface $mail,
        private RateLimiter $limiter,
        private AccessRevocation $access,
        private LegacyVaultConfirmation $legacy,
    ) {}

    /** À appeler après l'envoi de la réponse : sa durée révélerait quelles adresses ont un compte. */
    public function sendLink(string $email): void
    {
        $user = $this->emails->find($email);
        $limit = 'mot-de-passe-oublie:'.$user?->id;
        if (! $user || $this->broker()->getRepository()->recentlyCreatedToken($user)
            || $this->limiter->tooManyAttempts($limit, self::MAX_MAILS_PER_HOUR)) {
            return;
        }
        $this->limiter->hit($limit, 3600);

        // Compte antérieur à la bascule : son coffre s'active avec le mot de passe du compte et un
        // code reçu par courriel. Avec ce lien, la boîte de courriel suffirait à elle seule.
        $url = $this->legacy->concerns($user->clesUser) ? null : $this->url($user, $this->broker()->createToken($user));
        if (! $this->mail->send($user->email, new MotDePasseOublieMail($user, $url))) {
            $this->forgetLink($user);

            return;
        }
        ActivityLogService::log('mot_de_passe_oublie', $url ? 'Lien de réinitialisation envoyé' : 'Réinitialisation refusée : coffre pas encore activé', $user->id);
    }

    /** Compte visé par un lien encore valable, sinon null. */
    public function owner(int $userId, #[\SensitiveParameter] string $token): ?User
    {
        $user = User::find($userId);

        return $user && $this->broker()->tokenExists($user, $token) ? $user : null;
    }

    /** @return bool faux si le lien vient d'être utilisé ou a expiré */
    public function reset(User $user, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, ?string $ip, ?string $userAgent): bool
    {
        $changed = DB::transaction(function () use ($user, $token, $password): bool {
            // Une seule de deux requêtes simultanées supprime la ligne : le lien ne sert qu'une fois.
            if (! $this->broker()->tokenExists($user, $token) || ! $this->forgetLink($user)) {
                return false;
            }
            // Haché ici : le cast du modèle garderait tel quel un texte qui ressemble déjà à un hachage bcrypt.
            $user->update(['password' => Hash::make($password)]);
            $this->access->revokeAll($user);

            return true;
        });
        if ($changed) {
            ActivityLogService::log('mot_de_passe_reinitialise', 'Mot de passe du compte réinitialisé par courriel, tous les appareils déconnectés', $user->id);
            $this->mail->send($user->email, new MotDePasseChangeMail($user, (string) $ip, $userAgent ?? 'Appareil inconnu'));
        }

        return $changed;
    }

    /** Annule un lien en attente. */
    public function forgetLink(User $user): bool
    {
        return DB::table(config('auth.passwords.users.table'))->where('email', $user->getEmailForPasswordReset())->delete() > 0;
    }

    /** Toujours l'adresse officielle du site : l'en-tête Host de la requête peut être falsifié. */
    private function url(User $user, string $token): string
    {
        return rtrim((string) config('app.url'), '/').route('mot-de-passe.lien', ['user' => $user->id, 'token' => $token], false);
    }

    private function broker(): PasswordBroker
    {
        return Password::broker();
    }
}
