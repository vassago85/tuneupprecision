<?php

namespace App\Filament\Resources\Bookings\Pages;

use App\Filament\Resources\Bookings\BookingResource;
use App\Filament\Support\MarkAsPaidAction;
use App\Filament\Support\ResendPlacedEmailAction;
use App\Filament\Support\VerifyWithPaystackAction;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VerifyWithPaystackAction::make(),
            MarkAsPaidAction::make(),
            ResendPlacedEmailAction::make(),
            DeleteAction::make(),
        ];
    }
}
