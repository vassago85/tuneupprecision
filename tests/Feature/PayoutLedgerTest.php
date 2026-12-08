<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\Pages\PayoutLedger;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Payouts & reconciliation admin page: summary math, month filter,
 * on-demand sync action, and CSV export.
 */
class PayoutLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_xxx',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'paystack.subaccount_code' => 'ACCT_test',
        ]);
    }

    public function test_the_page_renders_and_sums_the_month_correctly(): void
    {
        $admin = User::factory()->create();

        // Two paid Paystack transactions this month, one already settled.
        $settled = PaystackSettlement::query()->create([
            'paystack_id' => 123,
            'status' => 'success',
            'subaccount_code' => 'ACCT_test',
            'total_amount_cents' => 50000,
            'total_fees_cents' => 1500,
            'effective_amount_cents' => 48500,
            'transactions_count' => 1,
            'settlement_date' => now()->startOfMonth()->addDay()->toDateString(),
        ]);

        $this->paidPayment(
            reference: 'tup_unsettled_1',
            amountCents: 30000,
            feesCents: 900,
            paidAt: now(),
            settlementId: null,
        );
        $this->paidPayment(
            reference: 'tup_settled_1',
            amountCents: 50000,
            feesCents: 1500,
            paidAt: now(),
            settlementId: $settled->id,
        );

        Livewire::actingAs($admin)
            ->test(PayoutLedger::class)
            ->assertViewHas('summary', function (array $summary): bool {
                return $summary['transactions'] === 2
                    && $summary['gross_cents'] === 80000       // 30000 + 50000
                    && $summary['fees_cents'] === 2400         // 900 + 1500
                    && $summary['net_cents'] === 77600         // gross - fees
                    && $summary['settled_cents'] === 48500     // just the settled payment's net
                    && $summary['pending_cents'] === 29100;    // just the unsettled payment's net
            });
    }

    public function test_switching_the_month_filters_the_ledger(): void
    {
        $admin = User::factory()->create();

        $this->paidPayment('tup_this_month', 20000, 500, now());
        $this->paidPayment('tup_last_month', 20000, 500, now()->subMonth());

        $page = Livewire::actingAs($admin)
            ->test(PayoutLedger::class)
            ->assertViewHas('summary', fn (array $s): bool => $s['transactions'] === 1);

        $page->set('selectedMonth', now()->subMonth()->format('Y-m'))
            ->assertViewHas('summary', fn (array $s): bool => $s['transactions'] === 1 && $s['gross_cents'] === 20000);
    }

    public function test_sync_action_calls_paystack_and_notifies(): void
    {
        $admin = User::factory()->create();

        Http::fake([
            'api.paystack.co/settlement*' => Http::response([
                'status' => true,
                'data' => [],
                'meta' => ['total' => 0, 'perPage' => 50, 'page' => 1, 'pageCount' => 1],
            ]),
        ]);

        Livewire::actingAs($admin)
            ->test(PayoutLedger::class)
            ->callAction('sync')
            ->assertNotified();

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/settlement'));
    }

    public function test_csv_export_streams_the_ledger_rows(): void
    {
        $admin = User::factory()->create();

        $this->paidPayment('tup_csv_one', 12345, 400, now(), null, 'Jane Buyer');

        /** @var PayoutLedger $page */
        $page = Livewire::actingAs($admin)
            ->test(PayoutLedger::class)
            ->instance();

        $response = $page->exportCsv();

        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();

        $this->assertStringContainsString('"Paid at",Reference,Payable,Customer', $csv);
        $this->assertStringContainsString('tup_csv_one', $csv);
        $this->assertStringContainsString('Jane Buyer', $csv);
        $this->assertStringContainsString('123.45', $csv); // 12345 cents → R123.45
        $this->assertStringContainsString('awaiting', $csv);
    }

    private function paidPayment(
        string $reference,
        int $amountCents,
        int $feesCents,
        mixed $paidAt,
        ?int $settlementId = null,
        string $customerName = 'Payer',
    ): Payment {
        $product = Product::query()->create([
            'name' => 'Test', 'slug' => 'test-'.uniqid(), 'category' => 'X',
            'price_cents' => $amountCents, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'customer_name' => $customerName,
            'email' => 'payer@example.com',
            'subtotal_cents' => $amountCents,
            'shipping_cents' => 0,
        ]);
        $order->orderItems()->create([
            'product_id' => $product->id,
            'name_snapshot' => 'Test',
            'price_cents_snapshot' => $amountCents,
            'qty' => 1,
        ]);

        return $order->payment()->create([
            'method' => PaymentMethod::Paystack->value,
            'amount_cents' => $amountCents,
            'status' => PaymentStatus::Paid->value,
            'reference' => $reference,
            'paid_at' => $paidAt,
            'paystack_settlement_id' => $settlementId,
            'gateway_payload' => [
                'reference' => $reference,
                'amount' => $amountCents,
                'fees' => $feesCents,
                'status' => 'success',
            ],
        ]);
    }
}
