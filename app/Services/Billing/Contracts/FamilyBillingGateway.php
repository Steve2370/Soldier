<?php

namespace App\Services\Billing\Contracts;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

interface FamilyBillingGateway
{
    public function checkout(User $user): RedirectResponse;

    public function portal(User $user): RedirectResponse;

    /**
     * Résilie immédiatement chez Stripe tous les abonnements qui peuvent encore être facturés.
     *
     * @return int nombre d'abonnements résiliés
     *
     * @throws ValidationException si Stripe ne confirme pas la résiliation
     */
    public function cancelAll(User $user): int;
}
