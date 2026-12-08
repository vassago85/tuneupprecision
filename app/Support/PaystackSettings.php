<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;
use BackedEnum;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Resolves the live Paystack configuration. Values saved on the admin
 * Paystack settings page (`settings` table, `paystack.*` keys) win over
 * the .env-based fallbacks in config/paystack.php and
 * config/services.paystack, and are applied over Laravel's runtime
 * config at boot so a deploy is not required to rotate a secret or
 * change the platform fee. Mirrors App\Support\MailSettings.
 *
 * Two values stay env-only (base URL, currency) because changing them
 * is a deploy-time decision, not a runtime one.
 *
 * Secret key and webhook secret are stored encrypted at rest and never
 * echoed back into the admin form — a blank save means "keep the
 * existing secret", mirroring Mailgun's API-key field.
 */
final class PaystackSettings
{
    /* --------------------------------------------------------------------- */
    /* Setting-table keys                                                     */
    /* --------------------------------------------------------------------- */

    public const string SUBACCOUNT_CODE_KEY = 'paystack.subaccount_code';

    public const string PUBLIC_KEY_KEY = 'paystack.public_key';

    public const string SECRET_KEY_KEY = 'paystack.secret_key';

    public const string WEBHOOK_SECRET_KEY = 'paystack.webhook_secret';

    public const string PLATFORM_FEE_CENTS_KEY = 'paystack.platform_fee_cents';

    public const string FEE_BEARER_KEY = 'paystack.fee_bearer';

    public const string VAT_TREATMENT_KEY = 'paystack.vat_treatment';

    /**
     * Keys stored encrypted at rest. A blank submission keeps the existing
     * value rather than wiping it (see {@see save()}).
     *
     * @var array<int, string>
     */
    private const array SECRET_KEYS = [
        self::SECRET_KEY_KEY,
        self::WEBHOOK_SECRET_KEY,
    ];

    /* --------------------------------------------------------------------- */
    /* Effective-value readers                                                */
    /* --------------------------------------------------------------------- */

    public static function subaccountCode(): ?string
    {
        $saved = trim((string) Setting::get(self::SUBACCOUNT_CODE_KEY));

        if ($saved !== '') {
            return $saved;
        }

        $fallback = trim((string) config('paystack.subaccount_code'));

        return $fallback === '' ? null : $fallback;
    }

    /**
     * The "Pay by card" button is only offered when every piece of the
     * gateway is in place: the secret key AND a subaccount to settle to.
     * Any one missing leaves checkout on EFT only, with no broken button
     * in the UI.
     */
    public static function enabled(): bool
    {
        return self::secretKey() !== null && self::subaccountCode() !== null;
    }

    public static function publicKey(): ?string
    {
        return self::stringOrNull(
            Setting::get(self::PUBLIC_KEY_KEY, config('services.paystack.public_key')),
        );
    }

    public static function secretKey(): ?string
    {
        return self::decryptedSecret(self::SECRET_KEY_KEY, (string) config('services.paystack.secret_key'));
    }

    public static function webhookSecret(): ?string
    {
        return self::decryptedSecret(self::WEBHOOK_SECRET_KEY, (string) config('services.paystack.webhook_secret'));
    }

    public static function platformFeeCents(): int
    {
        $saved = Setting::get(self::PLATFORM_FEE_CENTS_KEY);

        if ($saved === null || $saved === '') {
            return (int) config('paystack.platform_fee_cents');
        }

        return max(0, (int) $saved);
    }

    public static function feeBearer(): string
    {
        return self::stringOrNull(Setting::get(self::FEE_BEARER_KEY))
            ?? (string) config('paystack.fee_bearer');
    }

    public static function vatTreatment(): string
    {
        return self::stringOrNull(Setting::get(self::VAT_TREATMENT_KEY))
            ?? (string) config('paystack.vat_treatment');
    }

    /**
     * Snapshot of the effective settings, for seeding the Filament form.
     * The two secret values are returned blank — the form must never echo
     * the stored secret back. {@see save()} treats a blank secret as
     * "keep existing".
     *
     * @return array<string, string|int|null>
     */
    public static function details(): array
    {
        return [
            'subaccount_code' => self::subaccountCode(),
            'public_key' => self::publicKey(),
            'secret_key' => '',
            'webhook_secret' => '',
            'platform_fee_cents' => self::platformFeeCents(),
            'fee_bearer' => self::feeBearer(),
            'vat_treatment' => self::vatTreatment(),
        ];
    }

    /* --------------------------------------------------------------------- */
    /* Writers                                                                */
    /* --------------------------------------------------------------------- */

    /**
     * Persist a set of form values. Secret keys are encrypted at rest and
     * a blank submission keeps whatever was already stored — so an admin
     * opening the page and re-saving without re-typing the secret does
     * not accidentally wipe it.
     *
     * Form keys are the short names (`subaccount_code`, `secret_key`, …);
     * this method maps them onto the `paystack.*` Setting keys.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(array $data): void
    {
        $map = [
            'subaccount_code' => self::SUBACCOUNT_CODE_KEY,
            'public_key' => self::PUBLIC_KEY_KEY,
            'secret_key' => self::SECRET_KEY_KEY,
            'webhook_secret' => self::WEBHOOK_SECRET_KEY,
            'platform_fee_cents' => self::PLATFORM_FEE_CENTS_KEY,
            'fee_bearer' => self::FEE_BEARER_KEY,
            'vat_treatment' => self::VAT_TREATMENT_KEY,
        ];

        foreach ($map as $formKey => $settingKey) {
            if (! array_key_exists($formKey, $data)) {
                continue;
            }

            // Filament Select fields configured with ->options(EnumClass::class)
            // give us the BackedEnum object, not its string value — unwrap
            // before we treat anything as a string.
            $value = $data[$formKey] instanceof BackedEnum
                ? $data[$formKey]->value
                : $data[$formKey];

            if (in_array($settingKey, self::SECRET_KEYS, true)) {
                $value = is_string($value) ? trim($value) : $value;

                // Blank secret = keep the existing stored value. Only
                // write when the admin actually types a new one.
                if ($value === null || $value === '') {
                    continue;
                }

                Setting::put($settingKey, Crypt::encryptString((string) $value));

                continue;
            }

            if (is_string($value)) {
                $value = trim($value);
            }

            Setting::put($settingKey, $value === null || $value === '' ? null : (string) $value);
        }
    }

    /**
     * Push the effective settings onto Laravel's runtime config. Safe to
     * call on every request/worker boot; a no-op if the settings table
     * is absent (e.g. before the first migration).
     */
    public static function apply(): void
    {
        try {
            $details = self::details();

            // details() blanks the secret for the form; apply() needs the
            // real secret so HTTP calls can authenticate.
            $secret = self::secretKey();
            $webhookSecret = self::webhookSecret();
        } catch (Throwable) {
            // No settings table or DB connection yet (install/build step).
            return;
        }

        config([
            'services.paystack.public_key' => $details['public_key'] ?: config('services.paystack.public_key'),
            'services.paystack.secret_key' => $secret ?: config('services.paystack.secret_key'),
            'services.paystack.webhook_secret' => $webhookSecret ?: config('services.paystack.webhook_secret'),
            'paystack.subaccount_code' => $details['subaccount_code'] ?: config('paystack.subaccount_code'),
            'paystack.platform_fee_cents' => (int) ($details['platform_fee_cents'] ?? config('paystack.platform_fee_cents')),
            'paystack.fee_bearer' => $details['fee_bearer'] ?: config('paystack.fee_bearer'),
            'paystack.vat_treatment' => $details['vat_treatment'] ?: config('paystack.vat_treatment'),
        ]);
    }

    /* --------------------------------------------------------------------- */
    /* Internals                                                              */
    /* --------------------------------------------------------------------- */

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function decryptedSecret(string $settingKey, string $envFallback): ?string
    {
        $stored = Setting::get($settingKey);

        if (blank($stored)) {
            $env = trim($envFallback);

            return $env === '' ? null : $env;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            // Legacy / plaintext value — return as-is so it still works.
            return (string) $stored;
        }
    }
}
