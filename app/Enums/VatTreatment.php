<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How the configured platform fee is treated for VAT.
 *
 * `exclusive` — the fee in config is the ex-VAT amount; VAT is added on top.
 * `inclusive` — the fee in config already includes VAT; VAT is extracted.
 * `exempt`    — no VAT calculation (used when the platform fee is zero,
 *               which is the default for Tune Up Precision).
 */
enum VatTreatment: string implements HasLabel
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';
    case Exempt = 'exempt';

    public function getLabel(): string
    {
        return match ($this) {
            self::Exclusive => 'Exclusive (VAT added on top)',
            self::Inclusive => 'Inclusive (VAT already included)',
            self::Exempt => 'Exempt (no VAT)',
        };
    }
}
