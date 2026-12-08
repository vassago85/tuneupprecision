<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Paystack\ReconcilePaystackPayments;
use App\Support\PaystackSettings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * One-click rescue when Paystack's browser callback didn't come back:
 * asks Paystack whether the transaction succeeded and (if so) runs
 * MarkPaid. Available on Pending bookings and orders whose attached
 * Payment is already a Paystack row with a gateway reference — i.e.
 * the customer did start the Paystack flow, we just never heard back.
 */
class VerifyWithPaystackAction
{
    public static function make(): Action
    {
        return Action::make('verifyWithPaystack')
            ->label('Verify with Paystack')
            ->icon('heroicon-o-arrow-path')
            ->color('info')
            ->requiresConfirmation()
            ->modalHeading('Verify this payment with Paystack')
            ->modalDescription('Asks Paystack whether this transaction succeeded. If it did, the booking/order is marked paid and the confirmation emails fire.')
            ->visible(fn (Model $record): bool => static::canVerify($record))
            ->action(function (Model $record): void {
                $payment = static::paystackPayment($record);

                if (! $payment instanceof Payment) {
                    Notification::make()
                        ->title('No Paystack payment on file')
                        ->body('This record has no Paystack transaction to verify.')
                        ->warning()
                        ->send();

                    return;
                }

                $outcome = app(ReconcilePaystackPayments::class)->reconcileOne($payment);

                match ($outcome) {
                    'paid' => Notification::make()
                        ->title('Marked as paid')
                        ->body('Paystack confirmed the transaction and the booking/order is now Paid.')
                        ->success()
                        ->send(),
                    'pending' => Notification::make()
                        ->title('Still pending with Paystack')
                        ->body('Paystack has no success record for this reference yet. Try again later, or fall back to EFT.')
                        ->warning()
                        ->send(),
                    'error' => Notification::make()
                        ->title('Could not reach Paystack')
                        ->body('Verification call failed. Check storage/logs/laravel.log for paystack.reconcile.verify_failed.')
                        ->danger()
                        ->send(),
                };
            });
    }

    protected static function canVerify(Model $record): bool
    {
        if (! PaystackSettings::enabled()) {
            return false;
        }

        if (! ($record instanceof Booking || $record instanceof Order || $record instanceof Payment)) {
            return false;
        }

        $payment = static::paystackPayment($record);

        if (! $payment instanceof Payment
            || $payment->method !== PaymentMethod::Paystack
            || $payment->reference === null
            || $payment->reference === ''
        ) {
            return false;
        }

        // Show the action on any Pending payment (classic rescue), and
        // also on already-paid Paystack payments that are missing their
        // gateway_payload — one click backfills the fee/net data.
        return $payment->status === PaymentStatus::Pending
            || empty($payment->gateway_payload);
    }

    protected static function paystackPayment(Model $record): ?Payment
    {
        if ($record instanceof Payment) {
            return $record;
        }

        $payment = $record->payment()->first();

        return $payment instanceof Payment ? $payment : null;
    }
}
