<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Order;
use App\Support\Eft;
use App\Support\PaystackPayLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderPlaced extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Order $order,
        public bool $forCustomer = true,
    ) {}

    public function envelope(): Envelope
    {
        $reference = $this->order->reference;

        return new Envelope(
            subject: $this->forCustomer
                ? "Please pay by EFT to complete your order · {$reference}"
                : "New shop order (unpaid) · {$reference}",
            replyTo: $this->forCustomer
                ? []
                : [new Address($this->order->email, $this->order->customer_name)],
        );
    }

    public function content(): Content
    {
        $this->order->loadMissing('orderItems', 'payment');

        $payByCardUrl = $this->forCustomer
            ? PaystackPayLink::for($this->order, PaystackPayLink::EMAIL_LIFETIME_HOURS)
            : null;

        return new Content(
            markdown: 'emails.order-placed',
            with: [
                'order' => $this->order,
                'forCustomer' => $this->forCustomer,
                'eft' => Eft::details(),
                'payByCardUrl' => $payByCardUrl,
            ],
        );
    }
}
