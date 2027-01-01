<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * What kind of tax treatment a tax code stands for. Drives the tax
 * determination (E1) and the e-invoice category codes (UNTDID 5305: S, Z, E,
 * AE, K, G). NEVER rename a case value.
 */
enum TaxCategory: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    /** CH: special rate for accommodation (Beherbergung). */
    case Special = 'special';
    case Zero = 'zero';
    case Exempt = 'exempt';
    case ReverseCharge = 'reverse_charge';
    case IntraCommunity = 'intra_community';
    case Export = 'export';

    /** UNTDID 5305 duty/tax category code, as ZUGFeRD/XRechnung expect it. */
    public function untdidCode(): string
    {
        return match ($this) {
            self::Standard, self::Reduced, self::Special => 'S',
            self::Zero => 'Z',
            self::Exempt => 'E',
            self::ReverseCharge => 'AE',
            self::IntraCommunity => 'K',
            self::Export => 'G',
        };
    }

    /** Categories that never carry a rate above zero. */
    public function isZeroRated(): bool
    {
        return !\in_array($this, [self::Standard, self::Reduced, self::Special], true);
    }
}
