<?php

declare(strict_types=1);

namespace App\Erp\Money;

use App\Entity\Enum\TaxCategory;

/**
 * One document line as the totals calculator sees it. Quantity and unit
 * price are decimal strings ("2.5", "19.9900") so nothing passes through a
 * float; the unit price may carry up to four decimals (DECIMAL(19,4)).
 */
final readonly class TaxLine
{
    public function __construct(
        public string $quantity,
        public string $unitPriceNet,
        public string $taxRatePercent,
        public TaxCategory $taxCategory,
    ) {}
}
