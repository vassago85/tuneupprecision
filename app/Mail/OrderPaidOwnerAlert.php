<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alert Dirk whenever a paid shop order lands so he knows to pack and
 * dispatch. Fired from MarkPaid regardless of whether the money came
 * from Paystack or an admin EFT confirmation.
 */
class OrderPaidOwnerAlert extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public Order $order)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "PAID · {$this->order->reference} · {$this->order->total}",
            replyTo: filled($this->order->email)
                ? [new Address($this->order->email, $this->order->customer_name)]
                : [],
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing('orderItems.product', 'payment');

        return new Content(
            markdown: 'emails.order-paid-owner-alert',
            with: [
                'order' => $this->order,
                'payment' => $this->order->payment,
            ],
        );
    }
}
