<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\BookingStatus;
use App\Enums\OrderStatus;
use App\Mail\BookingPlaced;
use App\Mail\OrderPlaced;
use App\Models\Booking;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;

/**
 * Re-queue the customer-facing "please pay to secure your seat / order"
 * email. Useful when a customer says they never received it, or when
 * we've updated the template (e.g. added the "pay by card" button) and
 * want pending customers to receive the new copy.
 *
 * Only visible while the booking/order is actually in a state where
 * re-sending makes sense — Pending with an outstanding amount. A paid,
 * cancelled, or fulfilled record has nothing to prompt payment for.
 */
class ResendPlacedEmailAction
{
    public static function make(): Action
    {
        return Action::make('resendPlacedEmail')
            ->label('Re-send booking email')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Re-send the customer email')
            ->modalDescription(fn (Model $record): string => 'Re-queues the "please pay" email to '.($record->email ?? '—').'. Includes the EFT details and the pay-by-card link if Paystack is enabled.')
            ->visible(fn (Model $record): bool => static::canResend($record))
            ->action(function (Model $record): void {
                if ($record instanceof Booking) {
                    static::resendBookingEmail($record);
                } elseif ($record instanceof Order) {
                    static::resendOrderEmail($record);
                }
            });
    }

    protected static function canResend(Model $record): bool
    {
        if ($record instanceof Booking) {
            return $record->status === BookingStatus::Pending
                && filled($record->email)
                && (int) $record->amount_cents > 0;
        }

        if ($record instanceof Order) {
            return $record->status === OrderStatus::Pending
                && filled($record->email)
                && $record->totalCents() > 0;
        }

        return false;
    }

    protected static function resendBookingEmail(Booking $booking): void
    {
        $booking->loadMissing('trainingEvent.courseTemplate');

        Mail::to($booking->email)->queue(new BookingPlaced($booking, true));

        Notification::make()
            ->title('Email re-sent')
            ->body('Queued a fresh "please pay" email to '.$booking->email.'.')
            ->success()
            ->send();
    }

    protected static function resendOrderEmail(Order $order): void
    {
        $order->loadMissing('orderItems');

        Mail::to($order->email)->queue(new OrderPlaced($order, true));

        Notification::make()
            ->title('Email re-sent')
            ->body('Queued a fresh "please pay" email to '.$order->email.'.')
            ->success()
            ->send();
    }
}
