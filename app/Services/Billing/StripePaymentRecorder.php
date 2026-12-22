<?php

namespace App\Services\Billing;

use App\Models\StripePayment;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Garde une trace locale des paiements pour les statistiques. Rejouable : Stripe peut envoyer
 * deux fois le même événement, ou un échec après le paiement qui l'a réglé.
 */
final class StripePaymentRecorder
{
    /** @param array<string, mixed> $object facture (invoice.*) ou paiement (charge.refunded) */
    public function fromEvent(string $type, array $object, ?int $at = null): void
    {
        match ($type) {
            'invoice.payment_succeeded', 'invoice.paid' => $this->store($object, StripePayment::PAID,
                (int) ($object['amount_paid'] ?? 0), $object['status_transitions']['paid_at'] ?? $at),
            'invoice.payment_failed' => $this->store($object, StripePayment::FAILED,
                (int) ($object['amount_due'] ?? 0), $at),
            'charge.refunded' => $this->store($object, StripePayment::REFUNDED,
                (int) ($object['amount_refunded'] ?? 0), $at),
            default => null,
        };
    }

    private function store(array $object, string $status, int $amount, ?int $at): void
    {
        $id = $object['id'] ?? null;
        $customer = $object['customer'] ?? null;
        $currency = strtolower((string) ($object['currency'] ?? ''));
        if (! is_string($id) || ! is_string($customer) || $amount <= 0 || ! preg_match('/^[a-z]{3}$/', $currency)) {
            return;
        }
        // Un client inconnu vient d'un autre produit du même compte Stripe.
        $user = User::withTrashed()->where('stripe_id', $customer)->first();
        if (! $user) {
            return;
        }
        if ($status === StripePayment::FAILED && StripePayment::where('stripe_id', $id)->where('status', StripePayment::PAID)->exists()) {
            return;
        }

        StripePayment::updateOrCreate(['stripe_id' => $id], [
            'user_id' => $user->id, 'status' => $status, 'amount' => $amount, 'currency' => $currency,
            'occurred_at' => CarbonImmutable::createFromTimestampUTC($at ?? time()),
        ]);
    }
}
