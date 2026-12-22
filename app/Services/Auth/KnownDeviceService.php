<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;

/**
 * Reconnaît un navigateur déjà utilisé avec un compte, pour n'alerter que des
 * connexions depuis un nouvel appareil.
 *
 * Le navigateur garde un cookie par compte (chiffré par Laravel, HttpOnly). Ni
 * l'adresse IP ni le user-agent ne comptent : la première change sans arrêt, le
 * second change à chaque mise à jour et s'imite facilement.
 *
 * Le cookie ne donne aucun droit : il évite seulement le courriel d'alerte. Il est
 * lié au hachage du mot de passe, donc changer de mot de passe oublie tous les appareils.
 */
final readonly class KnownDeviceService
{
    /** 400 jours : durée maximale acceptée par les navigateurs, renouvelée à chaque connexion. */
    private const int MINUTES = 400 * 24 * 60;

    public function __construct(private QueueingFactory $cookies) {}

    public function isKnown(Request $request, User $user): bool
    {
        $value = $request->cookie($this->cookieName($user));

        return is_string($value) && hash_equals($this->fingerprint($user), $value);
    }

    public function remember(User $user): void
    {
        $this->cookies->queue($this->cookies->make($this->cookieName($user), $this->fingerprint($user), self::MINUTES));
    }

    public function cookieName(User $user): string
    {
        return 'soldier_appareil_'.$user->id;
    }

    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', 'appareil-connu|'.$user->id.'|'.$user->password, (string) config('app.key'));
    }
}
