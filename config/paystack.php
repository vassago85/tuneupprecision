<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Subaccount split payments
    |--------------------------------------------------------------------------
    |
    | Tune Up Precision does not have its own Paystack merchant account —
    | it rides on Charsley Digital's Paystack account as a Paystack
    | **subaccount** (an ACCT_… code pointing at Dirk's bank account).
    | Every charge is initialised with that subaccount so Paystack
    | settles the money directly to Dirk and only skims the optional
    | platform fee (defaults to zero) to the main account.
    |
    | This value is the .env fallback. The runtime source of truth is
    | the admin Settings page, which stores it under
    | `paystack.subaccount_code` in the `settings` table — see
    | App\Support\PaystackSettings.
    |
    */

    'subaccount_code' => env('PAYSTACK_SUBACCOUNT_CODE'),

    /*
    |--------------------------------------------------------------------------
    | Platform fee
    |--------------------------------------------------------------------------
    |
    | Flat amount (cents) the platform (Charsley Digital) skims from every
    | transaction before it settles to Dirk. Defaults to 0 — Dirk gets the
    | full amount and Charsley Digital just provides the Paystack rails.
    |
    | `vat_treatment` controls how `platform_fee_cents` is read:
    |   `exclusive` — fee is ex-VAT, 15% is added on top
    |   `inclusive` — fee already includes VAT, 15% is extracted
    |   `exempt`    — no VAT calculation (default while the fee is zero)
    |
    */

    'platform_fee_cents' => (int) env('PAYSTACK_PLATFORM_FEE_CENTS', 0),

    'vat_treatment' => env('PAYSTACK_VAT_TREATMENT', 'exempt'),

    'vat_rate_basis_points' => (int) env('PAYSTACK_VAT_RATE_BASIS_POINTS', 1500),

    /*
    |--------------------------------------------------------------------------
    | Paystack fee bearer
    |--------------------------------------------------------------------------
    |
    | Who carries Paystack's own ~2.9%+R1 processing fee on a split charge.
    |   `account`    — the platform (Charsley Digital) absorbs it.
    |   `subaccount` — Dirk's subaccount absorbs it. Default; the platform
    |                  is only providing the Paystack conduit.
    |
    */

    'fee_bearer' => env('PAYSTACK_FEE_BEARER', 'subaccount'),

];
