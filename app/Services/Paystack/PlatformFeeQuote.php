<?php

declare(strict_types=1);

namespace App\Services\Paystack;

use App\Enums\PaystackFeeBearer;
use App\Enums\VatTreatment;

/**
 * Value object: the platform-fee breakdown for a single transaction.
 *
 * `transactionChargeCents` is what gets sent to Paystack as
 * `transaction_charge` — it's the whole platform cut (fee + any VAT),
 * because Paystack only knows about one number.
 */
final readonly class PlatformFeeQuote
{
    public function __construct(
        public int $grossCents,
        public int $platformFeeCents,
        public int $vatOnFeeCents,
        public int $transactionChargeCents,
        public PaystackFeeBearer $bearer,
        public VatTreatment $vatTreatment,
        public int $vatRateBasisPoints,
        public int $estimatedSubaccountShareCents,
    ) {}
}
