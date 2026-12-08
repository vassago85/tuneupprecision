<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Paystack settlement batch — i.e. one lump sum that Paystack has
 * paid out (or is about to pay out) into a bank account. For a
 * subaccount-split setup this is "the money Paystack moved to Dirk's
 * bank for a given day's transactions."
 */
class PaystackSettlement extends Model
{
    protected $fillable = [
        'paystack_id',
        'domain',
        'status',
        'subaccount_code',
        'currency',
        'total_amount_cents',
        'total_fees_cents',
        'effective_amount_cents',
        'transactions_count',
        'settlement_date',
        'settled_at',
        'raw_payload',
        'synced_at',
        'pending_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'paystack_id' => 'integer',
            'total_amount_cents' => 'integer',
            'total_fees_cents' => 'integer',
            'effective_amount_cents' => 'integer',
            'transactions_count' => 'integer',
            'settlement_date' => 'date',
            'settled_at' => 'datetime',
            'synced_at' => 'datetime',
            'pending_notified_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::get(fn (): string => Money::format((int) $this->total_amount_cents));
    }

    protected function totalFees(): Attribute
    {
        return Attribute::get(fn (): string => Money::format((int) $this->total_fees_cents));
    }

    protected function effectiveAmount(): Attribute
    {
        return Attribute::get(fn (): string => Money::format((int) $this->effective_amount_cents));
    }
}
