<?php

declare(strict_types=1);

namespace App\Erp\Money;

use App\Entity\Enum\TaxCategory;

/**
 * Result of {@see TotalsCalculator}. All amounts are minor units (cents,
 * Rappen) of $currency, the app-wide money convention.
 */
final readonly class DocumentTotals
{
    /**
     * @param list<int> $lineNetMinor net amount of each input line, same order
     * @param list<array{category: TaxCategory, ratePercent: string, netMinor: int, taxMinor: int}> $taxBreakdown one entry per (category, rate)
     */
    public function __construct(
        public string $currency,
        public array $lineNetMinor,
        public array $taxBreakdown,
        public int $netMinor,
        public int $taxMinor,
        public int $grossMinor,
    ) {}
}
