<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\ServiceAssignment;
use App\Entity\TimeEntry;
use Brick\Math\BigDecimal;

/** One invoice line a billing run would create — time (grouped or one entry) or one subscription period. */
final readonly class PlannedLine
{
    public const string TIME = 'time';
    public const string SUBSCRIPTION = 'subscription';

    /** @param list<TimeEntry> $timeEntries */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $description,
        public string $quantity,
        public string $unit,
        public int $unitPriceMinor,
        public int $netMinor,
        public int $minutes = 0,
        public array $timeEntries = [],
        public ?ServiceAssignment $assignment = null,
        public ?\DateTimeImmutable $periodStart = null,
        public ?\DateTimeImmutable $periodEnd = null,
    ) {}

    /** Unit price in major units with four decimals, as BusinessDocumentLine stores it. */
    public function unitPriceNet(): string
    {
        return (string) BigDecimal::ofUnscaledValue($this->unitPriceMinor, 2)->toScale(4);
    }
}
