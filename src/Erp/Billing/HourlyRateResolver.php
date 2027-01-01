<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\Customer;
use App\Entity\HourlyRate;
use App\Entity\TimeEntry;

/**
 * Picks the hourly rate for a time entry from a workspace's rates
 * ({@see HourlyRate} explains the order). Built once per run from all rates
 * of the workspace; resolving is then a pure in-memory lookup.
 */
final class HourlyRateResolver
{
    /** @var list<HourlyRate> most specific first, then latest validFrom first */
    private array $rates;

    /** @param iterable<HourlyRate> $rates */
    public function __construct(iterable $rates)
    {
        $list = [];
        foreach ($rates as $rate) {
            $list[] = $rate;
        }
        usort($list, static fn (HourlyRate $a, HourlyRate $b) => $b->specificity() <=> $a->specificity()
            ?: ($b->getValidFrom()?->format('Y-m-d') ?? '') <=> ($a->getValidFrom()?->format('Y-m-d') ?? ''));
        $this->rates = $list;
    }

    /**
     * The rate for the entry, billed to $customer (the customer of its
     * project), or null when no rate matches.
     */
    public function resolve(TimeEntry $entry, Customer $customer): ?HourlyRate
    {
        $day = $entry->getStartsAt()->format('Y-m-d');
        foreach ($this->rates as $rate) {
            if (self::matches($rate->getProject(), $entry->getProject())
                && self::matches($rate->getCustomer(), $customer)
                && self::matches($rate->getUser(), $entry->getUser())
                && self::matches($rate->getTypeOfWork(), $entry->getTypeOfWork())
                && ($rate->getValidFrom() === null || $rate->getValidFrom()->format('Y-m-d') <= $day)) {
                return $rate;
            }
        }

        return null;
    }

    /** An empty dimension matches anything; a set one only the same record. */
    private static function matches(?object $rateValue, ?object $entryValue): bool
    {
        if ($rateValue === null) {
            return true;
        }
        if ($entryValue === null) {
            return false;
        }
        if ($rateValue === $entryValue) {
            return true;
        }
        $a = method_exists($rateValue, 'getId') ? $rateValue->getId() : null;
        $b = method_exists($entryValue, 'getId') ? $entryValue->getId() : null;

        return $a !== null && $b !== null && $a->equals($b);
    }
}
