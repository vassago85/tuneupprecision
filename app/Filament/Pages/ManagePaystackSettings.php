<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\PaystackSettings;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ManagePaystackSettings extends Page
{
    protected string $view = 'filament.pages.manage-paystack-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Paystack';

    protected static ?string $title = 'Paystack subaccount';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'subaccount_code' => PaystackSettings::subaccountCode(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Subaccount')
                    ->description('The Paystack subaccount (ACCT_…) that receives every card payment on the site. Create it once in the Paystack dashboard against the correct bank account, then paste the code here — it can be changed later without a deploy.')
                    ->schema([
                        TextInput::make('subaccount_code')
                            ->label('Subaccount code')
                            ->placeholder('ACCT_xxxxxxxxxxxx')
                            ->maxLength(255)
                            ->helperText('Leave blank to fall back to the .env value. Blank in both places disables the "Pay by card" button on checkout.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $value = trim((string) ($data['subaccount_code'] ?? ''));

        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, $value === '' ? null : $value);

        Notification::make()
            ->title('Paystack settings saved')
            ->success()
            ->send();
    }

    /**
     * Expose the live status + env-sourced values to the view so the admin
     * can see whether card payments are actually turned on without having
     * to SSH to check .env. Secret key presence only — never the value.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        return [
            'enabled' => PaystackSettings::enabled(),
            'secret_key_set' => trim((string) config('services.paystack.secret_key')) !== '',
            'public_key_set' => trim((string) config('services.paystack.public_key')) !== '',
            'webhook_secret_set' => trim((string) config('services.paystack.webhook_secret')) !== '',
            'env_subaccount_code' => trim((string) config('paystack.subaccount_code')) ?: null,
            'platform_fee_cents' => (int) config('paystack.platform_fee_cents'),
            'fee_bearer' => (string) config('paystack.fee_bearer'),
            'vat_treatment' => (string) config('paystack.vat_treatment'),
        ];
    }
}
