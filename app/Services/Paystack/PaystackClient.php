<?php

declare(strict_types=1);

namespace App\Services\Paystack;

use App\Enums\PaystackFeeBearer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Thin, testable wrapper around the handful of Paystack endpoints the
 * Tune Up Precision checkout actually uses. Trimmed down from the full
 * shootingsports PaystackClient — no subscriptions, no subaccount CRUD
 * (the one subaccount is created by hand in the Paystack dashboard and
 * its ACCT_ code is stored in Settings or .env).
 *
 * All calls are synchronous — the Paystack API responds in ~200 ms from
 * ZA and moving to a queue just adds cases where a redirect races an
 * unfinished job.
 *
 * Docs referenced (Dec 2026):
 *   POST /transaction/initialize   https://paystack.com/docs/api/transaction/
 *   GET  /transaction/verify/:ref  https://paystack.com/docs/api/transaction/
 *   POST /refund                   https://paystack.com/docs/payments/refunds/
 */
class PaystackClient
{
    private string $baseUrl;

    private string $secretKey;

    public function __construct(?string $secretKey = null, ?string $baseUrl = null)
    {
        $this->secretKey = $secretKey ?? (string) config('services.paystack.secret_key');
        $this->baseUrl = rtrim($baseUrl ?? (string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
    }

    /**
     * Start a split charge against a subaccount. The subaccount receives
     * the money minus the flat `transaction_charge` (which the platform
     * keeps) and, depending on `bearer`, either side pays Paystack's own
     * processing fee.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{authorization_url: string, access_code: string, reference: string}
     */
    public function initializeSplitTransaction(
        string $email,
        int $amountCents,
        string $subaccountCode,
        int $transactionChargeCents,
        string $bearer,
        string $callbackUrl,
        ?string $reference = null,
        array $metadata = [],
    ): array {
        if ($subaccountCode === '') {
            throw new InvalidArgumentException('A Paystack subaccount code is required.');
        }

        if (! in_array($bearer, [PaystackFeeBearer::Account->value, PaystackFeeBearer::Subaccount->value], true)) {
            throw new InvalidArgumentException('Bearer must be account (platform) or subaccount.');
        }

        if ($amountCents < 1) {
            throw new InvalidArgumentException('Amount must be at least 1 cent.');
        }

        if ($transactionChargeCents < 0 || $transactionChargeCents >= $amountCents) {
            throw new InvalidArgumentException('The platform charge must be less than the amount collected.');
        }

        $payload = [
            'email' => $email,
            'amount' => $amountCents,
            'currency' => config('services.paystack.currency', 'ZAR'),
            'callback_url' => $callbackUrl,
            'reference' => $reference ?? $this->generateReference(),
            'metadata' => $metadata,
            'subaccount' => $subaccountCode,
            'transaction_charge' => $transactionChargeCents,
            'bearer' => $bearer,
        ];

        $response = $this->request()
            ->post($this->baseUrl.'/transaction/initialize', $payload)
            ->throw()
            ->json();

        $this->ensureOk($response, 'initializeSplitTransaction');

        return [
            'authorization_url' => (string) ($response['data']['authorization_url'] ?? ''),
            'access_code' => (string) ($response['data']['access_code'] ?? ''),
            'reference' => (string) ($response['data']['reference'] ?? $payload['reference']),
        ];
    }

    /**
     * Verify a returned transaction. Callback pages MUST call this before
     * crediting anything — the Paystack redirect itself carries only a
     * reference string, which is trivial to forge.
     *
     * @return array<string, mixed> the full `data` object from Paystack,
     *                              including `status`, `amount`, `fees`,
     *                              `customer`, `subaccount`, `paid_at`
     */
    public function verifyTransaction(string $reference): array
    {
        if ($reference === '') {
            throw new InvalidArgumentException('A transaction reference is required.');
        }

        $response = $this->request()
            ->get($this->baseUrl.'/transaction/verify/'.urlencode($reference))
            ->throw()
            ->json();

        $this->ensureOk($response, 'verifyTransaction');

        return (array) ($response['data'] ?? []);
    }

    /**
     * Full refund when $amountCents is null. Partial when it is set.
     * Reason is required and sent as both merchant and customer notes.
     *
     * @return array<string, mixed>
     */
    public function createRefund(string $transactionReference, string $reason, ?int $amountCents = null): array
    {
        if ($transactionReference === '') {
            throw new InvalidArgumentException('A transaction reference is required.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('A refund reason is required.');
        }

        if ($amountCents !== null && $amountCents < 1) {
            throw new InvalidArgumentException('A partial refund amount must be at least 1 cent.');
        }

        $payload = [
            'transaction' => $transactionReference,
            'currency' => config('services.paystack.currency', 'ZAR'),
            'merchant_note' => $reason,
            'customer_note' => $reason,
        ];

        if ($amountCents !== null) {
            $payload['amount'] = $amountCents;
        }

        $response = $this->request()
            ->post($this->baseUrl.'/refund', $payload)
            ->throw()
            ->json();

        $this->ensureOk($response, 'createRefund');

        return (array) ($response['data'] ?? []);
    }

    /**
     * List settlement batches. One "settlement" is a single lump sum
     * Paystack has paid (or is about to pay) to a bank account — for
     * subaccount splits this is the daily payout into the subaccount's
     * linked bank. Paged; call multiple times until `meta.pageCount`
     * is exhausted.
     *
     * Docs: https://paystack.com/docs/api/settlement/
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listSettlements(
        ?string $from = null,
        ?string $to = null,
        ?string $subaccount = null,
        int $perPage = 50,
        int $page = 1,
    ): array {
        $query = array_filter([
            'from' => $from,
            'to' => $to,
            'subaccount' => $subaccount,
            'perPage' => $perPage,
            'page' => $page,
        ], static fn ($v) => $v !== null && $v !== '');

        $response = $this->request()
            ->get($this->baseUrl.'/settlement', $query)
            ->throw()
            ->json();

        $this->ensureOk($response, 'listSettlements');

        return [
            'data' => (array) ($response['data'] ?? []),
            'meta' => (array) ($response['meta'] ?? []),
        ];
    }

    /**
     * List every transaction included in a given settlement batch.
     * Lets us tie each `Payment` row back to the day it actually
     * landed in Dirk's bank.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listSettlementTransactions(
        int|string $settlementId,
        int $perPage = 100,
        int $page = 1,
    ): array {
        $response = $this->request()
            ->get(
                $this->baseUrl.'/settlement/'.urlencode((string) $settlementId).'/transactions',
                ['perPage' => $perPage, 'page' => $page],
            )
            ->throw()
            ->json();

        $this->ensureOk($response, 'listSettlementTransactions');

        return [
            'data' => (array) ($response['data'] ?? []),
            'meta' => (array) ($response['meta'] ?? []),
        ];
    }

    /**
     * Verify the HMAC-SHA512 signature Paystack attaches to every webhook.
     * MUST be run against the raw request body — any re-serialisation of
     * the JSON produces a mismatch.
     */
    public static function verifyWebhookSignature(string $rawBody, string $signature, string $secretKey): bool
    {
        $expected = hash_hmac('sha512', $rawBody, $secretKey);

        return hash_equals($expected, $signature);
    }

    /**
     * Paystack signs webhooks with the secret key. A dedicated webhook
     * secret overrides that when one has been configured.
     */
    public static function webhookSigningSecret(): string
    {
        $dedicated = (string) config('services.paystack.webhook_secret');

        return $dedicated !== '' ? $dedicated : (string) config('services.paystack.secret_key');
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->secretKey)
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->connectTimeout(5);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function ensureOk(array $response, string $op): void
    {
        $status = $response['status'] ?? false;

        if ($status === true) {
            return;
        }

        $message = (string) ($response['message'] ?? 'Unknown Paystack error');

        throw new RuntimeException("Paystack {$op} failed: {$message}");
    }

    private function generateReference(): string
    {
        // Prefix so it's obvious in the Paystack dashboard which
        // integration a transaction came from. Underscore-safe.
        return 'tup_'.now()->format('YmdHis').'_'.Str::lower(Str::random(10));
    }
}
