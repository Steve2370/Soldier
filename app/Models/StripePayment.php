<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Paiement annoncé par Stripe : montant en cents et état, jamais de carte ni d'adresse. */
class StripePayment extends Model
{
    public const string PAID = 'paid';

    public const string FAILED = 'failed';

    public const string REFUNDED = 'refunded';

    public $timestamps = false;

    protected $fillable = ['stripe_id', 'user_id', 'status', 'amount', 'currency', 'occurred_at'];

    protected $casts = ['occurred_at' => 'datetime', 'amount' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
