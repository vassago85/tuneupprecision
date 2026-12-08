<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who carries Paystack's own processing fee on a split charge.
 *
 * `account`    — the platform Paystack merchant (Charsley Digital) eats
 *                Paystack's ~2.9%+R1. Set this if you want Dirk to see the
 *                exact amount he charged land in his settlement.
 * `subaccount` — the subaccount (Dirk) eats the Paystack fee. This is
 *                the default: you are only the Paystack conduit, not
 *                the merchant who should be out of pocket on fees.
 */
enum PaystackFeeBearer: string implements HasLabel
{
    case Account = 'account';
    case Subaccount = 'subaccount';

    public function getLabel(): string
    {
        return match ($this) {
            self::Account => 'Platform (Charsley Digital)',
            self::Subaccount => 'Subaccount (Tune Up Precision)',
        };
    }
}
