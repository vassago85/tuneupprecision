<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\PaystackSettlement;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Head's-up for Dirk: Paystack has lined up a payout to his bank for a
 * day's transactions, so he can expect the money to clear in the next
 * couple of business days. All we know is what Paystack tells us —
 * we have no bank feed — so this is "expected", not "landed".
 */
class PaystackSettlementExpected extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public PaystackSettlement $settlement)
    {
    }

    public function envelope(): Envelope
    {
        $amount = Money::format((int) $this->settlement->effective_amount_cents);
        $ref = (string) $this->settlement->paystack_id;

        return new Envelope(
            subject: "Expect {$amount} in your bank in the next few days · settlement #{$ref}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.paystack-settlement-expected',
            with: [
                'settlement' => $this->settlement,
            ],
        );
    }
}
