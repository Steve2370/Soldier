<?php

namespace App\Console\Commands;

use App\Models\StripePayment;
use App\Services\Billing\StripePaymentRecorder;
use Illuminate\Console\Command;
use Laravel\Cashier\Cashier;
use Stripe\Exception\ApiErrorException;

/** Reprend les paiements d'avant le tableau de bord. Lit Stripe, n'y change rien ; rejouable. */
final class ImportStripePayments extends Command
{
    protected $signature = 'soldier:importer-paiements';

    protected $description = 'Importe les paiements passés de Stripe dans les statistiques (lecture seule chez Stripe)';

    public function handle(StripePaymentRecorder $payments): int
    {
        if (! config('cashier.secret')) {
            $this->error('Stripe n’est pas configuré (STRIPE_SECRET).');

            return self::FAILURE;
        }

        try {
            $stripe = Cashier::stripe();
            foreach ($stripe->invoices->all(['limit' => 100])->autoPagingIterator() as $invoice) {
                $type = match (true) {
                    $invoice->status === 'paid' => 'invoice.payment_succeeded',
                    in_array($invoice->status, ['open', 'uncollectible'], true) && $invoice->attempt_count > 0 => 'invoice.payment_failed',
                    default => null,
                };
                if ($type) {
                    $payments->fromEvent($type, $invoice->toArray(), $invoice->created);
                }
            }
            foreach ($stripe->refunds->all(['limit' => 100, 'expand' => ['data.charge']])->autoPagingIterator() as $refund) {
                if (is_object($refund->charge)) {
                    $payments->fromEvent('charge.refunded', $refund->charge->toArray(), $refund->created);
                }
            }
        } catch (ApiErrorException $e) {
            $this->error('Stripe ne répond pas correctement ('.$e::class.'). Relancez la commande : elle reprend sans doublon.');

            return self::FAILURE;
        }

        $this->info('Paiements enregistrés : '.StripePayment::count());

        return self::SUCCESS;
    }
}
