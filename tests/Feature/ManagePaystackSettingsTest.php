<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ManagePaystackSettings;
use App\Models\Setting;
use App\Models\User;
use App\Support\PaystackSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin-page coverage for the Paystack settings dashboard. The underlying
 * resolution rules (Setting wins over env, PaystackSettings::enabled()
 * gating) are proven end-to-end by PaystackCheckoutTest; this file covers
 * the admin form's own save, encrypt-at-rest, blank-keeps-existing,
 * apply-to-live-config, and status-card reporting.
 */
class ManagePaystackSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => '',
            'services.paystack.public_key' => '',
            'services.paystack.webhook_secret' => '',
            'paystack.subaccount_code' => null,
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'subaccount',
            'paystack.vat_treatment' => 'exempt',
        ]);
    }

    public function test_admin_can_save_a_subaccount_code_which_persists(): void
    {
        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'subaccount_code' => 'ACCT_xyz123',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('ACCT_xyz123', Setting::get(PaystackSettings::SUBACCOUNT_CODE_KEY));
        $this->assertSame('ACCT_xyz123', PaystackSettings::subaccountCode());
    }

    public function test_saving_a_subaccount_code_trims_surrounding_whitespace(): void
    {
        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'subaccount_code' => '   ACCT_trimmed   ',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('ACCT_trimmed', Setting::get(PaystackSettings::SUBACCOUNT_CODE_KEY));
    }

    public function test_saving_a_blank_subaccount_nulls_the_setting_so_env_takes_over(): void
    {
        config(['paystack.subaccount_code' => 'ACCT_envfallback']);
        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_fromsettings');

        $this->assertSame('ACCT_fromsettings', PaystackSettings::subaccountCode());

        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm(['subaccount_code' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(Setting::get(PaystackSettings::SUBACCOUNT_CODE_KEY));
        $this->assertSame('ACCT_envfallback', PaystackSettings::subaccountCode());
    }

    public function test_the_mount_pre_fills_the_form_with_the_currently_effective_value(): void
    {
        config(['paystack.subaccount_code' => 'ACCT_envfallback']);
        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_fromsettings');

        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->assertFormSet([
                'subaccount_code' => 'ACCT_fromsettings',
            ]);
    }

    public function test_admin_can_save_the_secret_key_which_is_stored_encrypted_and_never_echoed_back(): void
    {
        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'secret_key' => 'sk_live_super_secret_value',
                'public_key' => 'pk_live_safe_to_show',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $storedSecret = Setting::get(PaystackSettings::SECRET_KEY_KEY);
        $this->assertNotNull($storedSecret);
        $this->assertNotSame('sk_live_super_secret_value', $storedSecret,
            'Secret key must be encrypted at rest, not stored in plaintext.');
        $this->assertSame('sk_live_super_secret_value', Crypt::decryptString((string) $storedSecret));

        // Decrypted on read via the helper.
        $this->assertSame('sk_live_super_secret_value', PaystackSettings::secretKey());

        // Public key: not a secret, stored plain.
        $this->assertSame('pk_live_safe_to_show', Setting::get(PaystackSettings::PUBLIC_KEY_KEY));

        // Re-mounting the page must NOT echo the stored secret into the form.
        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->assertFormSet([
                'secret_key' => '',
                'webhook_secret' => '',
                'public_key' => 'pk_live_safe_to_show',
            ]);
    }

    public function test_re_saving_the_form_with_a_blank_secret_keeps_the_stored_secret(): void
    {
        Setting::put(
            PaystackSettings::SECRET_KEY_KEY,
            Crypt::encryptString('sk_live_already_there'),
        );
        $this->assertSame('sk_live_already_there', PaystackSettings::secretKey());

        $admin = User::factory()->create();

        // Open the form (secret field is empty by design) and re-save
        // without typing anything.
        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'subaccount_code' => 'ACCT_abc',
                'secret_key' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('sk_live_already_there', PaystackSettings::secretKey(),
            'A blank secret save must keep the existing key, not wipe it.');
    }

    public function test_apply_pushes_saved_settings_onto_the_live_config(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_envdefault',
            'services.paystack.public_key' => 'pk_test_envdefault',
            'paystack.subaccount_code' => 'ACCT_envdefault',
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'account',
            'paystack.vat_treatment' => 'exclusive',
        ]);

        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_fromdb');
        Setting::put(PaystackSettings::PUBLIC_KEY_KEY, 'pk_live_fromdb');
        Setting::put(PaystackSettings::SECRET_KEY_KEY, Crypt::encryptString('sk_live_fromdb'));
        Setting::put(PaystackSettings::PLATFORM_FEE_CENTS_KEY, '2500');
        Setting::put(PaystackSettings::FEE_BEARER_KEY, 'subaccount');
        Setting::put(PaystackSettings::VAT_TREATMENT_KEY, 'exempt');

        PaystackSettings::apply();

        $this->assertSame('ACCT_fromdb', config('paystack.subaccount_code'));
        $this->assertSame('pk_live_fromdb', config('services.paystack.public_key'));
        $this->assertSame('sk_live_fromdb', config('services.paystack.secret_key'));
        $this->assertSame(2500, config('paystack.platform_fee_cents'));
        $this->assertSame('subaccount', config('paystack.fee_bearer'));
        $this->assertSame('exempt', config('paystack.vat_treatment'));
    }

    public function test_admin_can_save_platform_fee_fee_bearer_and_vat_treatment(): void
    {
        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'subaccount_code' => 'ACCT_abc',
                'platform_fee_rands' => 12.50,
                'fee_bearer' => 'account',
                'vat_treatment' => 'inclusive',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('1250', Setting::get(PaystackSettings::PLATFORM_FEE_CENTS_KEY));
        $this->assertSame(1250, PaystackSettings::platformFeeCents());
        $this->assertSame('account', PaystackSettings::feeBearer());
        $this->assertSame('inclusive', PaystackSettings::vatTreatment());
    }

    public function test_status_reports_enabled_only_when_both_secret_key_and_subaccount_are_set(): void
    {
        // Baseline: nothing set anywhere → disabled.
        $status = (new ManagePaystackSettings)->getStatus();
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['secret_key_set']);
        $this->assertNull($status['env_subaccount_code']);

        // Save a secret in the DB → still disabled (no subaccount yet).
        Setting::put(PaystackSettings::SECRET_KEY_KEY, Crypt::encryptString('sk_live_x'));
        $status = (new ManagePaystackSettings)->getStatus();
        $this->assertTrue($status['secret_key_set']);
        $this->assertFalse($status['enabled']);

        // Add the subaccount → enabled flips on.
        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_abc');
        $status = (new ManagePaystackSettings)->getStatus();
        $this->assertTrue($status['enabled']);
    }
}
