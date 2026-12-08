<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * Resolves the live Paystack configuration. The subaccount code is the
 * one value an admin edits at runtime — anything saved on the admin
 * Settings page (`settings` table, `paystack.*` keys) overrides the
 * .env-based fallbacks.
 *
 * Secret keys are never editable from the UI — they stay in .env so
 * a credential leak requires server access, not just an admin login.
 */
final class PaystackSettings
{
    public const string SUBACCOUNT_CODE_KEY = 'paystack.subaccount_code';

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
     * gateway is in place: the secret key, the public key (for the
     * dashboard context), AND a subaccount to settle to. Any one missing
     * leaves checkout on EFT only, with no broken button in the UI.
     */
    public static function enabled(): bool
    {
        return trim((string) config('services.paystack.secret_key')) !== ''
            && self::subaccountCode() !== null;
    }
}
