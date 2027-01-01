<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\Customer;
use App\Entity\TaxCode;

/**
 * What a billing run would put on one customer's invoice, plus the reasons
 * why something was left out (warnings with the number of affected entries
 * and their minutes).
 */
final class CustomerBill
{
    /** @var list<PlannedLine> */
    public array $timeLines = [];

    /** @var list<PlannedLine> */
    public array $subscriptionLines = [];

    /** @var array<string, array{count: int, minutes: int}> */
    public array $warnings = [];

    public function __construct(
        public readonly Customer $customer,
        public readonly string $currency,
        public readonly ?TaxCode $taxCode,
    ) {}

    public function addTime(PlannedLine $line): void { $this->timeLines[] = $line; }

    public function addSubscription(PlannedLine $line): void { $this->subscriptionLines[] = $line; }

    public function warn(string $code, int $minutes): void
    {
        $this->warnings[$code] ??= ['count' => 0, 'minutes' => 0];
        ++$this->warnings[$code]['count'];
        $this->warnings[$code]['minutes'] += $minutes;
    }

    public function hasLines(): bool
    {
        return $this->timeLines !== [] || $this->subscriptionLines !== [];
    }

    /** A draft can be created: something to bill and a tax code for it. */
    public function isBillable(): bool
    {
        return $this->hasLines() && $this->taxCode !== null;
    }

    public function netMinor(): int
    {
        return array_sum(array_map(static fn (PlannedLine $l) => $l->netMinor, [...$this->timeLines, ...$this->subscriptionLines]));
    }

    public function timeEntryCount(): int
    {
        return array_sum(array_map(static fn (PlannedLine $l) => \count($l->timeEntries), $this->timeLines));
    }

    public function minutes(): int
    {
        return array_sum(array_map(static fn (PlannedLine $l) => $l->minutes, $this->timeLines));
    }

    /** Grouped time by name; single entries stay in chronological order. */
    public function sortLines(bool $chronological): void
    {
        if (!$chronological) {
            usort($this->timeLines, static fn (PlannedLine $a, PlannedLine $b) => strcasecmp($a->name, $b->name));
        }
        usort($this->subscriptionLines, static fn (PlannedLine $a, PlannedLine $b) => strcasecmp($a->name, $b->name) ?: $a->periodStart <=> $b->periodStart);
    }
}
