<?php

declare(strict_types=1);

namespace App\Services\Paystack;

use App\Mail\PaystackSettlementExpected;
use App\Models\Payment;
use App\Models\PaystackSettlement;
use App\Support\OwnerInbox;
use App\Support\PaystackSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Pulls settlement batches from Paystack, upserts them into
 * `paystack_settlements`, and links each included `Payment` row to
 * its batch via `paystack_settlement_id`. Idempotent — safe to re-run.
 *
 * Normally driven by the scheduled `payouts:sync` command once a day,
 * and by the "Sync now" button on the Payouts & reconciliation admin
 * page when someone wants fresh data on-demand.
 */
class SyncPaystackSettlements
{
    public function __construct(private readonly PaystackClient $client)
    {
    }

    /**
     * @return array{settlements_synced: int, transactions_linked: int, pending_notifications_sent: int, from: string, to: string}
     */
    public function run(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $from ??= CarbonImmutable::now()->subDays(60)->startOfDay();
        $to ??= CarbonImmutable::now()->endOfDay();

        $subaccount = PaystackSettings::subaccountCode();

        $settlementsSynced = 0;
        $transactionsLinked = 0;
        $pendingNotificationsSent = 0;
        $page = 1;
        $perPage = 50;

        do {
            $response = $this->client->listSettlements(
                from: $from->toDateString(),
                to: $to->toDateString(),
                subaccount: $subaccount !== '' ? $subaccount : null,
                perPage: $perPage,
                page: $page,
            );

            foreach ($response['data'] as $settlement) {
                $settlementModel = $this->upsertSettlement($settlement);

                if ($settlementModel !== null) {
                    $settlementsSynced++;
                    $transactionsLinked += $this->linkTransactions($settlementModel);

                    if ($this->notifyIfPending($settlementModel)) {
                        $pendingNotificationsSent++;
                    }
                }
            }

            $meta = $response['meta'] ?? [];
            $pageCount = (int) ($meta['pageCount'] ?? 1);
            $page++;
        } while ($page <= $pageCount);

        return [
            'settlements_synced' => $settlementsSynced,
            'transactions_linked' => $transactionsLinked,
            'pending_notifications_sent' => $pendingNotificationsSent,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
        ];
    }

    /**
     * Fire the "expect R{x} in your bank" email once per settlement.
     *
     * Only sends when the settlement is on the in-flight side of
     * Paystack's lifecycle (pending / processing / queued) and we
     * haven't already notified for it. Status is Paystack's own say-so;
     * we have no bank feed. Settlements that arrive already-success,
     * or that are failed/reversed, get no email — nothing actionable to
     * tell Dirk in those cases.
     *
     * The timestamp is stamped BEFORE queueing the mail so a mid-run
     * crash can't double-fire on retry; the trade-off is a dropped
     * queue job would silently skip the alert for that settlement.
     */
    private function notifyIfPending(PaystackSettlement $settlement): bool
    {
        if ($settlement->pending_notified_at !== null) {
            return false;
        }

        if (! in_array($settlement->status, ['pending', 'processing', 'queued'], true)) {
            return false;
        }

        if ((int) $settlement->effective_amount_cents <= 0) {
            return false;
        }

        $settlement->forceFill(['pending_notified_at' => now()])->save();

        Mail::to(OwnerInbox::email())->queue(new PaystackSettlementExpected($settlement));

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertSettlement(array $data): ?PaystackSettlement
    {
        $paystackId = (int) ($data['id'] ?? 0);

        if ($paystackId === 0) {
            Log::warning('paystack.settlement.skipped_no_id', ['payload' => $data]);

            return null;
        }

        $subaccountCode = (string) ($data['subaccount']['subaccount_code'] ?? '');

        return PaystackSettlement::query()->updateOrCreate(
            ['paystack_id' => $paystackId],
            [
                'domain' => (string) ($data['domain'] ?? ''),
                'status' => (string) ($data['status'] ?? 'pending'),
                'subaccount_code' => $subaccountCode !== '' ? $subaccountCode : null,
                'currency' => (string) ($data['currency'] ?? 'ZAR'),
                'total_amount_cents' => (int) ($data['total_amount'] ?? 0),
                'total_fees_cents' => (int) ($data['total_fees'] ?? 0),
                'effective_amount_cents' => (int) ($data['effective_amount'] ?? 0),
                'transactions_count' => (int) ($data['total_processed'] ?? 0),
                'settlement_date' => $this->parseDate($data['settlement_date'] ?? null),
                'settled_at' => $this->parseDateTime($data['updatedAt'] ?? $data['updated_at'] ?? null),
                'raw_payload' => $data,
                'synced_at' => now(),
            ],
        );
    }

    /**
     * Fetch the transactions in this settlement and stamp each matching
     * `Payment` with `paystack_settlement_id`. Walks all pages. Any
     * reference we don't know (e.g. a non-TUP transaction on a shared
     * subaccount) is silently ignored.
     */
    private function linkTransactions(PaystackSettlement $settlement): int
    {
        $linked = 0;
        $page = 1;
        $perPage = 100;

        do {
            try {
                $response = $this->client->listSettlementTransactions(
                    settlementId: $settlement->paystack_id,
                    perPage: $perPage,
                    page: $page,
                );
            } catch (Throwable $exception) {
                // Pending or failed settlements can 404 on this endpoint.
                // Log once and move on — we'll retry on the next sync.
                Log::info('paystack.settlement.transactions_unavailable', [
                    'settlement_id' => $settlement->paystack_id,
                    'status' => $settlement->status,
                    'error' => $exception->getMessage(),
                ]);

                return $linked;
            }

            $references = collect($response['data'] ?? [])
                ->pluck('reference')
                ->filter()
                ->map(fn ($ref): string => (string) $ref)
                ->values()
                ->all();

            if ($references !== []) {
                $linked += Payment::query()
                    ->whereIn('reference', $references)
                    ->whereNull('paystack_settlement_id')
                    ->update(['paystack_settlement_id' => $settlement->id]);
            }

            $meta = $response['meta'] ?? [];
            $pageCount = (int) ($meta['pageCount'] ?? 1);
            $page++;
        } while ($page <= $pageCount);

        return $linked;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function parseDateTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
