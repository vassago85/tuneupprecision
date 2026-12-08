<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\PaystackFeeBearer;
use App\Enums\VatTreatment;
use App\Support\PaystackSettings;
use BackedEnum;
use Filament\Forms\Components\Select;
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

    protected static ?string $title = 'Paystack settings';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public function mount(): void
    {
        $details = PaystackSettings::details();

        // Secrets are already blanked in details() so the form never
        // echoes the stored value back. Platform fee is stored as cents
        // but shown as rands so admins can type "25.00".
        $this->form->fill([
            ...$details,
            'platform_fee_rands' => (int) ($details['platform_fee_cents'] ?? 0) / 100,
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

                Section::make('API credentials')
                    ->description('Keys from your Paystack dashboard (Settings → API Keys & Webhooks). Test keys start sk_test_ / pk_test_; live keys start sk_live_ / pk_live_. Secrets are stored encrypted — leave blank to keep the existing value.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('public_key')
                            ->label('Public key')
                            ->placeholder('pk_live_… or pk_test_…')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('secret_key')
                            ->label('Secret key')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->placeholder('•••••••• — leave blank to keep the current key')
                            ->helperText('Stored encrypted. Leave blank to keep the existing key.')
                            ->maxLength(255),
                        TextInput::make('webhook_secret')
                            ->label('Webhook signing secret')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->placeholder('•••••••• — leave blank to use the secret key')
                            ->helperText('Optional. Blank here falls back to the secret key for webhook HMAC verification.')
                            ->maxLength(255),
                    ]),

                Section::make('Platform fee')
                    ->description('A flat per-transaction fee skimmed by the main account before the rest settles to the subaccount. Zero means the subaccount receives the full amount.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('platform_fee_rands')
                            ->label('Platform fee')
                            ->prefix('R')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required()
                            ->helperText('0.00 skims nothing — the full amount settles to the subaccount.'),
                        Select::make('fee_bearer')
                            ->label('Paystack processing fee carried by')
                            ->options(PaystackFeeBearer::class)
                            ->required()
                            ->helperText('Who absorbs Paystack\'s ~2.9%+R1. "Subaccount" means it comes off the settlement; "Platform" means the main account pays it.'),
                        Select::make('vat_treatment')
                            ->label('VAT treatment on the platform fee')
                            ->options(VatTreatment::class)
                            ->required()
                            ->columnSpanFull()
                            ->helperText('"Exempt" skips VAT (use this while the platform fee is zero).'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        // Convert the rands form field back to cents for storage.
        $data['platform_fee_cents'] = (int) round(((float) ($data['platform_fee_rands'] ?? 0)) * 100);
        unset($data['platform_fee_rands']);

        PaystackSettings::save($data);

        // Push the fresh values onto the live config so the status card
        // below rerenders with them without a page reload.
        PaystackSettings::apply();

        Notification::make()
            ->title('Paystack settings saved')
            ->body('New card payments will use these settings straight away.')
            ->success()
            ->send();
    }

    /**
     * Expose the live status + env-sourced values to the view so the admin
     * can see whether card payments are actually turned on without having
     * to SSH to check .env. Secret presence only — never the value.
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        return [
            'enabled' => PaystackSettings::enabled(),
            'secret_key_set' => PaystackSettings::secretKey() !== null,
            'public_key_set' => PaystackSettings::publicKey() !== null,
            'webhook_secret_set' => PaystackSettings::webhookSecret() !== null,
            'env_subaccount_code' => trim((string) config('paystack.subaccount_code')) ?: null,
            'platform_fee_cents' => PaystackSettings::platformFeeCents(),
            'fee_bearer' => PaystackSettings::feeBearer(),
            'vat_treatment' => PaystackSettings::vatTreatment(),
        ];
    }
}
