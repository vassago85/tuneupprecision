<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Booking;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alert Dirk whenever a paid booking lands — either from a Paystack
 * card payment completing or from an admin ticking "mark as paid" on
 * an EFT booking. Lets him know a seat is locked in and what the
 * amount was without having to open the admin dashboard.
 */
class BookingPaidOwnerAlert extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(public Booking $booking)
    {
    }

    public function envelope(): Envelope
    {
        $amount = Money::format((int) $this->booking->amount_cents);

        return new Envelope(
            subject: "PAID · {$this->booking->reference} · {$amount}",
            replyTo: filled($this->booking->email)
                ? [new Address($this->booking->email, $this->booking->customer_name)]
                : [],
        );
    }

    public function content(): Content
    {
        $this->booking->loadMissing('trainingEvent.courseTemplate', 'payment');

        return new Content(
            markdown: 'emails.booking-paid-owner-alert',
            with: [
                'booking' => $this->booking,
                'event' => $this->booking->trainingEvent,
                'payment' => $this->booking->payment,
            ],
        );
    }
}
