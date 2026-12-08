<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Pages\ManagePaystackSettings;
use App\Models\Setting;
use App\Models\User;
use App\Support\PaystackSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin-page coverage for the Paystack subaccount settings. The underlying
 * resolution rules (Setting wins over env, PaystackSettings::enabled()
 * gating) are proven end-to-end by PaystackCheckoutTest; this file covers
 * the Filament page's own form, save, trim, and status-card reporting.
 */
class ManagePaystackSettingsTest extends TestCase
{
    use RefreshDatabase;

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

        // First seed a saved value so we can prove blanking it drops back to env.
        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_fromsettings');
        $this->assertSame('ACCT_fromsettings', PaystackSettings::subaccountCode());

        $admin = User::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManagePaystackSettings::class)
            ->fillForm([
                'subaccount_code' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(Setting::get(PaystackSettings::SUBACCOUNT_CODE_KEY));
        $this->assertSame('ACCT_envfallback', PaystackSettings::subaccountCode(),
            'A blank admin save must fall through to the env fallback, not strand the gateway with no subaccount.');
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

    public function test_status_reports_enabled_only_when_both_secret_key_and_subaccount_are_set(): void
    {
        config([
            'services.paystack.secret_key' => 'sk_test_xxx',
            'services.paystack.public_key' => 'pk_test_xxx',
            'services.paystack.webhook_secret' => null,
            'paystack.subaccount_code' => null,
            'paystack.platform_fee_cents' => 0,
            'paystack.fee_bearer' => 'subaccount',
            'paystack.vat_treatment' => 'exempt',
        ]);

        // Secret key present, subaccount missing → disabled.
        $page = new ManagePaystackSettings;
        $status = $page->getStatus();

        $this->assertFalse($status['enabled']);
        $this->assertTrue($status['secret_key_set']);
        $this->assertTrue($status['public_key_set']);
        $this->assertFalse($status['webhook_secret_set']);
        $this->assertNull($status['env_subaccount_code']);
        $this->assertSame(0, $status['platform_fee_cents']);
        $this->assertSame('subaccount', $status['fee_bearer']);
        $this->assertSame('exempt', $status['vat_treatment']);

        // Add the subaccount via Settings → enabled flips on.
        Setting::put(PaystackSettings::SUBACCOUNT_CODE_KEY, 'ACCT_abc');

        $status = (new ManagePaystackSettings)->getStatus();
        $this->assertTrue($status['enabled']);

        // Drop the secret key → enabled flips back off even with a subaccount.
        config(['services.paystack.secret_key' => '']);

        $status = (new ManagePaystackSettings)->getStatus();
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['secret_key_set']);
    }
}
