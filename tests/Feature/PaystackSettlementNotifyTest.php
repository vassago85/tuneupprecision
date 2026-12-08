<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\PaystackSettlementExpected;
use App\Models\PaystackSettlement;
use App\Models\Setting;
use App\Services\Paystack\SyncPaystackSettlements;
use App\Support\OwnerInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The daily `payouts:sync` job emails Dirk a head's-up when Paystack
 * queues a settlement for his bank. Only one email per settlement; no
 * email for settlements that arrive already-success (we missed the
 * in-flight window) or that are failed/reversed (nothing actionable).
 */
class PaystackSettlementNotifyTest extends TestCase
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

        Setting::put('paystack.subaccount_code', 'ACCT_test');
    }

    public function test_a_newly_pending_settlement_emails_dirk_once(): void
    {
        Mail::fake();
        $this->fakeListSettlements([
            $this->settlementPayload(id: 111, status: 'pending', effective: 48102, settlementDate: '2026-12-09'),
        ]);

        $summary = app(SyncPaystackSettlements::class)->run();

        $this->assertSame(1, $summary['settlements_synced']);
        $this->assertSame(1, $summary['pending_notifications_sent']);

        Mail::assertQueued(PaystackSettlementExpected::class, 1);
        Mail::assertQueued(PaystackSettlementExpected::class, function (PaystackSettlementExpected $mail): bool {
            return $mail->hasTo(OwnerInbox::email())
                && (int) $mail->settlement->paystack_id === 111
                && (int) $mail->settlement->effective_amount_cents === 48102;
        });

        $settlement = PaystackSettlement::query()->firstWhere('paystack_id', 111);
        $this->assertNotNull($settlement->pending_notified_at);
    }

    public function test_re_running_sync_does_not_re_fire_the_pending_email(): void
    {
        Mail::fake();
        $this->fakeListSettlements([
            $this->settlementPayload(id: 222, status: 'pending', effective: 10000),
        ]);

        app(SyncPaystackSettlements::class)->run();
        Mail::assertQueued(PaystackSettlementExpected::class, 1);

        // Second run against the same (still-pending) settlement.
        app(SyncPaystackSettlements::class)->run();
        Mail::assertQueued(PaystackSettlementExpected::class, 1);
    }

    public function test_a_settlement_already_in_success_status_does_not_fire_the_email(): void
    {
        // Common case: TUP's sync lags Paystack's T+1 run, so by the
        // time we first see the settlement it's already paid out.
        // Nothing actionable to tell Dirk — the money is either in
        // his bank or on the way and he'll see it on his statement.
        Mail::fake();
        $this->fakeListSettlements([
            $this->settlementPayload(id: 333, status: 'success', effective: 50000),
        ]);

        $summary = app(SyncPaystackSettlements::class)->run();

        $this->assertSame(1, $summary['settlements_synced']);
        $this->assertSame(0, $summary['pending_notifications_sent']);
        Mail::assertNotQueued(PaystackSettlementExpected::class);

        $settlement = PaystackSettlement::query()->firstWhere('paystack_id', 333);
        $this->assertNull($settlement->pending_notified_at);
    }

    public function test_failed_and_reversed_settlements_do_not_fire_the_email(): void
    {
        Mail::fake();
        $this->fakeListSettlements([
            $this->settlementPayload(id: 444, status: 'failed', effective: 10000),
            $this->settlementPayload(id: 555, status: 'reversed', effective: 20000),
        ]);

        $summary = app(SyncPaystackSettlements::class)->run();

        $this->assertSame(2, $summary['settlements_synced']);
        $this->assertSame(0, $summary['pending_notifications_sent']);
        Mail::assertNotQueued(PaystackSettlementExpected::class);
    }

    public function test_zero_amount_settlements_are_silent(): void
    {
        Mail::fake();
        $this->fakeListSettlements([
            $this->settlementPayload(id: 666, status: 'pending', effective: 0),
        ]);

        app(SyncPaystackSettlements::class)->run();

        Mail::assertNotQueued(PaystackSettlementExpected::class);
    }

    public function test_notification_subject_includes_the_amount_and_settlement_reference(): void
    {
        $settlement = PaystackSettlement::query()->create([
            'paystack_id' => 777,
            'status' => 'pending',
            'subaccount_code' => 'ACCT_test',
            'currency' => 'ZAR',
            'total_amount_cents' => 50000,
            'total_fees_cents' => 1898,
            'effective_amount_cents' => 48102,
            'transactions_count' => 2,
            'settlement_date' => now()->toDateString(),
            'raw_payload' => [],
            'synced_at' => now(),
        ]);

        $mail = new PaystackSettlementExpected($settlement);
        $mail->envelope();

        $this->assertStringContainsString('R481.02', $mail->envelope()->subject);
        $this->assertStringContainsString('#777', $mail->envelope()->subject);

        $html = $mail->render();
        $this->assertStringContainsString('R481.02', $html);
        $this->assertStringContainsString('#777', $html);
        $this->assertStringContainsString('Paystack has queued a payout', $html);
    }

    /* ----- helpers ---------------------------------------------------- */

    /**
     * @param  array<int, array<string, mixed>>  $settlements
     */
    private function fakeListSettlements(array $settlements): void
    {
        Http::fake([
            'api.paystack.co/settlement*' => Http::response([
                'status' => true,
                'message' => 'Settlements retrieved',
                'data' => $settlements,
                'meta' => ['total' => count($settlements), 'perPage' => 50, 'page' => 1, 'pageCount' => 1],
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settlementPayload(
        int $id,
        string $status,
        int $effective,
        string $settlementDate = '2026-12-09',
    ): array {
        return [
            'id' => $id,
            'domain' => 'test',
            'status' => $status,
            'currency' => 'ZAR',
            'total_amount' => $effective + 1898,
            'total_fees' => 1898,
            'effective_amount' => $effective,
            'total_processed' => 2,
            'settlement_date' => $settlementDate,
            'updatedAt' => now()->toIso8601String(),
            'subaccount' => ['subaccount_code' => 'ACCT_test'],
        ];
    }
}
