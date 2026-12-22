<?php

namespace App\Services\Auth;

use App\Mail\NouvelleConnexionMail;
use App\Models\User;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Http\Request;

/**
 * Alerte « Nouvelle connexion » : même règle pour le mot de passe, Google, GitHub et
 * les passkeys. À appeler une fois la connexion complète, second facteur compris.
 */
final readonly class LoginAlertService
{
    public function __construct(
        private KnownDeviceService $devices,
        private MailDeliveryInterface $mailDelivery,
    ) {}

    /** Courriel uniquement si ce navigateur n'a encore jamais servi avec ce compte. */
    public function connected(Request $request, User $user): void
    {
        $connuOuAlerte = $this->devices->isKnown($request, $user) || $this->mailDelivery->send($user->email, new NouvelleConnexionMail(
            $user, $request->ip(), $request->userAgent() ?? 'Appareil inconnu', now()->format('d/m/Y à H:i')
        ));

        // Alerte non partie : l'appareil reste inconnu, la prochaine connexion réessaiera.
        if ($connuOuAlerte) {
            $this->devices->remember($user);
        }
    }

    /** L'appareil qui crée le compte est connu d'office : rien à signaler. */
    public function registered(User $user): void
    {
        $this->devices->remember($user);
    }
}
