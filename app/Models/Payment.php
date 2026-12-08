<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Payment extends Model
{
    /** @use HasFactory<\Database\Factories\PaymentFactory> */
    use HasFactory;

    protected $fillable = [
        'payable_type',
        'payable_id',
        'method',
        'reference',
        'amount_cents',
        'status',
        'paid_at',
        'proof_path',
        'gateway_ref',
        'gateway_payload',
        'paystack_settlement_id',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'amount_cents' => 'integer',
            'paid_at' => 'datetime',
            'gateway_payload' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<PaystackSettlement, $this>
     */
    public function paystackSettlement(): BelongsTo
    {
        return $this->belongsTo(PaystackSettlement::class);
    }

    /**
     * Display amount, e.g. "R1 850.00".
     */
    protected function amount(): Attribute
    {
        return Attribute::get(fn (): string => Money::format((int) $this->amount_cents));
    }

    /**
     * Paystack's own processing fee for this transaction (cents). Read
     * from the verify-response payload we store on `gateway_payload`.
     */
    public function paystackFeeCents(): int
    {
        $payload = $this->gateway_payload ?? [];

        return (int) ($payload['fees'] ?? 0);
    }

    /**
     * The flat platform fee the main account skimmed off this
     * transaction before the split to the subaccount (cents).
     */
    public function platformFeeCents(): int
    {
        $payload = $this->gateway_payload ?? [];

        // Paystack echoes `transaction_charge` back on the verify response
        // when the transaction was initialized with one.
        return (int) ($payload['transaction_charge'] ?? 0);
    }

    /**
     * Net amount the subaccount (Dirk) receives from this transaction
     * after Paystack's fee and the platform fee. Only meaningful when
     * `bearer=subaccount` — which is TUP's configured default.
     */
    public function netToSubaccountCents(): int
    {
        return max(
            0,
            (int) $this->amount_cents - $this->paystackFeeCents() - $this->platformFeeCents(),
        );
    }
}
