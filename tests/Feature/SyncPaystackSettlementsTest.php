<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Models\Product;
use App\Services\Paystack\SyncPaystackSettlements;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SyncPaystackSettlements pulls settlement batches from Paystack,
 * upserts them into paystack_settlements, and stamps the linked
 * Payment rows with paystack_settlement_id. Idempotent and tolerant
 * of unknown references (e.g. transactions on a shared subaccount
 * that don't belong to this site).
 */
class SyncPaystackSettlementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.paystack.secret_key' => 'sk_test_xxx',
            'services.paystack.base_url' => 'https://api.paystack.co',
            'services.paystack.currency' => 'ZAR',
            'paystack.subaccount_code' => 'ACCT_test',
        ]);
    }

    public function test_sync_upserts_settlements_and_links_matching_payments(): void
    {
        $payment = $this->paidPayment(reference: 'tup_20261205_abcd1234', amountCents: 50000, feesCents: 1500);

        Http::fake([
            'api.paystack.co/settlement*' => Http::sequence()
                ->push($this->settlementListResponse([
                    [
                        'id' => 900001,
                        'status' => 'success',
                        'total_amount' => 50000,
                        'total_fees' => 1500,
                        'effective_amount' => 48500,
                        'total_processed' => 1,
                        'settlement_date' => '2026-12-06',
                        'updatedAt' => '2026-12-06T08:30:00.000Z',
                        'subaccount' => ['subaccount_code' => 'ACCT_test'],
                    ],
                ]))
                ->push($this->settlementTransactionsResponse([
                    ['reference' => 'tup_20261205_abcd1234'],
                    ['reference' => 'unknown_reference_from_sibling_site'],
                ])),
        ]);

        $result = app(SyncPaystackSettlements::class)->run(
            CarbonImmutable::parse('2026-12-01'),
            CarbonImmutable::parse('2026-12-31'),
        );

        $this->assertSame(1, $result['settlements_synced']);
        $this->assertSame(1, $result['transactions_linked']);

        $settlement = PaystackSettlement::query()->firstOrFail();
        $this->assertSame(900001, $settlement->paystack_id);
        $this->assertSame('success', $settlement->status);
        $this->assertSame(50000, $settlement->total_amount_cents);
        $this->assertSame(1500, $settlement->total_fees_cents);
        $this->assertSame(48500, $settlement->effective_amount_cents);
        $this->assertSame('ACCT_test', $settlement->subaccount_code);
        $this->assertNotNull($settlement->settled_at);

        $this->assertSame($settlement->id, $payment->fresh()->paystack_settlement_id);
    }

    public function test_running_the_sync_twice_is_idempotent(): void
    {
        $payment = $this->paidPayment(reference: 'tup_20261205_zzzz0001', amountCents: 25000, feesCents: 1000);

        $settlementPage = $this->settlementListResponse([
            [
                'id' => 900002,
                'status' => 'success',
                'total_amount' => 25000,
                'total_fees' => 1000,
                'effective_amount' => 24000,
                'total_processed' => 1,
                'settlement_date' => '2026-12-06',
                'subaccount' => ['subaccount_code' => 'ACCT_test'],
            ],
        ]);
        $txPage = $this->settlementTransactionsResponse([
            ['reference' => 'tup_20261205_zzzz0001'],
        ]);

        Http::fake([
            'api.paystack.co/settlement*' => Http::sequence()
                ->push($settlementPage)->push($txPage)
                ->push($settlementPage)->push($txPage),
        ]);

        $sync = app(SyncPaystackSettlements::class);
        $sync->run(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));
        $sync->run(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));

        $this->assertSame(1, PaystackSettlement::query()->count(), 'Settlements must be upserted, not duplicated.');
        $this->assertSame(1, Payment::query()->whereNotNull('paystack_settlement_id')->count());
        $this->assertSame($payment->fresh()->paystack_settlement_id, PaystackSettlement::query()->first()?->id);
    }

    public function test_pending_settlement_whose_transactions_endpoint_404s_is_still_stored(): void
    {
        Http::fake([
            'api.paystack.co/settlement?*' => Http::response($this->settlementListResponse([
                [
                    'id' => 900003,
                    'status' => 'pending',
                    'total_amount' => 10000,
                    'total_fees' => 500,
                    'effective_amount' => 9500,
                    'total_processed' => 1,
                    'settlement_date' => '2026-12-07',
                    'subaccount' => ['subaccount_code' => 'ACCT_test'],
                ],
            ])),
            'api.paystack.co/settlement/900003/*' => Http::response(
                ['status' => false, 'message' => 'Settlement transactions not available'],
                404,
            ),
        ]);

        $result = app(SyncPaystackSettlements::class)->run(
            CarbonImmutable::parse('2026-12-01'),
            CarbonImmutable::parse('2026-12-31'),
        );

        $this->assertSame(1, $result['settlements_synced']);
        $this->assertSame(0, $result['transactions_linked']);
        $this->assertSame('pending', PaystackSettlement::query()->firstOrFail()->status);
    }

    public function test_the_artisan_command_runs_the_sync(): void
    {
        Http::fake([
            'api.paystack.co/settlement*' => Http::response($this->settlementListResponse([])),
        ]);

        $this->artisan('payouts:sync', ['--days' => 7])
            ->expectsOutputToContain('Settlements synced:')
            ->expectsOutputToContain('Pending payout alerts sent:')
            ->assertExitCode(0);
    }

    public function test_the_artisan_command_short_circuits_when_paystack_is_disabled(): void
    {
        config(['paystack.subaccount_code' => null]);
        config(['services.paystack.secret_key' => null]);

        Http::fake();

        $this->artisan('payouts:sync')
            ->expectsOutputToContain('Paystack is not configured')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    /* ----- helpers ---------------------------------------------------- */

    private function paidPayment(string $reference, int $amountCents, int $feesCents): Payment
    {
        $product = Product::query()->create([
            'name' => 'Test', 'slug' => 'test-'.uniqid(), 'category' => 'X',
            'price_cents' => $amountCents, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $order = Order::query()->create([
            'customer_name' => 'Payer',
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
            'paid_at' => now(),
            'gateway_payload' => [
                'reference' => $reference,
                'amount' => $amountCents,
                'fees' => $feesCents,
                'status' => 'success',
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function settlementListResponse(array $items): array
    {
        return [
            'status' => true,
            'message' => 'Settlements retrieved',
            'data' => $items,
            'meta' => ['total' => count($items), 'perPage' => 50, 'page' => 1, 'pageCount' => 1],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function settlementTransactionsResponse(array $items): array
    {
        return [
            'status' => true,
            'message' => 'Settlement transactions retrieved',
            'data' => $items,
            'meta' => ['total' => count($items), 'perPage' => 100, 'page' => 1, 'pageCount' => 1],
        ];
    }
}
