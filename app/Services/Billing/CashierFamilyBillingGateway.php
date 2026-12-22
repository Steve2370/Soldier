<?php

namespace App\Services\Billing;

use App\Models\User;
use App\Services\Billing\Contracts\FamilyBillingGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\Subscription;

final class CashierFamilyBillingGateway implements FamilyBillingGateway
{
    public function checkout(User $user): RedirectResponse
    {
        $price = config('services.stripe.price_famille');
        if (! is_string($price) || ! preg_match('/^price_[a-zA-Z0-9]+$/', $price)
            || ! config('cashier.secret') || ! config('cashier.webhook.secret')) {
            $this->unavailable();
        }

        try {
            return $user->newSubscription('famille', $price)->checkout([
                'success_url' => route('pricing.succes').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('pricing'),
            ])->redirect();
        } catch (ApiErrorException $exception) {
            // Stripe messages may contain customer or request details; do not expose them.
            Log::warning('Stripe checkout unavailable', ['exception_type' => $exception::class]);
            $this->unavailable();
        }
    }

    public function portal(User $user): RedirectResponse
    {
        if (! $user->stripe_id || ! config('cashier.secret')) {
            $this->unavailable();
        }

        try {
            return $user->redirectToBillingPortal(route('pricing'));
        } catch (ApiErrorException $exception) {
            Log::warning('Stripe portal unavailable', ['exception_type' => $exception::class]);
            $this->unavailable();
        }
    }

    public function cancelAll(User $user): int
    {
        $subscriptions = $user->subscriptions()
            ->whereNotIn('stripe_status', [Subscription::STATUS_CANCELED, Subscription::STATUS_INCOMPLETE_EXPIRED])
            ->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }
        if (! config('cashier.secret')) {
            $this->cancellationFailed();
        }

        foreach ($subscriptions as $subscription) {
            try {
                $subscription->cancelNow();
            } catch (ApiErrorException $exception) {
                // Déjà résilié ou expiré chez Stripe (webhook manqué) : plus rien n'est facturé.
                if ($exception->getStripeCode() === ErrorObject::CODE_RESOURCE_MISSING) {
                    $subscription->markAsCanceled();

                    continue;
                }
                Log::warning('Stripe cancellation unavailable', ['exception_type' => $exception::class]);
                $this->cancellationFailed();
            }
        }

        return $subscriptions->count();
    }

    private function cancellationFailed(): never
    {
        throw ValidationException::withMessages(['billing' => 'Votre abonnement n’a pas pu être résilié : votre compte n’a pas été supprimé. Réessayez plus tard ou contactez le support.']);
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['billing' => 'Le service de paiement est indisponible pour le moment. Aucun accès payé n’a été activé. Réessayez plus tard ou contactez le support.']);
    }
}
