<?php

declare(strict_types=1);

namespace App\Erp\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;

/**
 * Document totals the way e-invoices are validated (EN 16931, ZUGFeRD/
 * XRechnung business rules BR-CO-10…17, BR-S-08):
 *
 *  1. each line net = quantity × unit price, rounded half-up to the
 *     currency's minor unit;
 *  2. lines are grouped by tax category and rate;
 *  3. tax is computed ONCE per group on the group's net sum and rounded —
 *     not per line, which drifts by cents on long documents and makes the
 *     KoSIT validator reject the invoice;
 *  4. gross = net + tax.
 *
 * Exact decimal arithmetic throughout (brick/math); no floats.
 */
final class TotalsCalculator
{
    /** @param list<TaxLine> $lines */
    public function calculate(string $currency, array $lines): DocumentTotals
    {
        $digits = Currency::of(strtoupper($currency))->getDefaultFractionDigits();

        $lineNet = [];
        /** @var array<string, array{category: \App\Entity\Enum\TaxCategory, ratePercent: string, net: BigDecimal}> $groups */
        $groups = [];

        foreach ($lines as $line) {
            $net = BigDecimal::of($line->quantity)
                ->multipliedBy(BigDecimal::of($line->unitPriceNet))
                ->toScale($digits, RoundingMode::HalfUp);
            $lineNet[] = $this->toMinor($net, $digits);

            $rate = BigDecimal::of($line->taxRatePercent)->toScale(2, RoundingMode::HalfUp);
            $key = $line->taxCategory->value . '|' . $rate;
            $groups[$key] ??= ['category' => $line->taxCategory, 'ratePercent' => (string) $rate, 'net' => BigDecimal::zero()];
            $groups[$key]['net'] = $groups[$key]['net']->plus($net);
        }

        $breakdown = [];
        $netTotal = BigDecimal::zero();
        $taxTotal = BigDecimal::zero();
        foreach ($groups as $group) {
            $tax = $group['net']
                ->multipliedBy($group['ratePercent'])
                ->dividedBy(100, $digits, RoundingMode::HalfUp);
            $breakdown[] = [
                'category' => $group['category'],
                'ratePercent' => $group['ratePercent'],
                'netMinor' => $this->toMinor($group['net'], $digits),
                'taxMinor' => $this->toMinor($tax, $digits),
            ];
            $netTotal = $netTotal->plus($group['net']);
            $taxTotal = $taxTotal->plus($tax);
        }

        return new DocumentTotals(
            currency: strtoupper($currency),
            lineNetMinor: $lineNet,
            taxBreakdown: $breakdown,
            netMinor: $this->toMinor($netTotal, $digits),
            taxMinor: $this->toMinor($taxTotal, $digits),
            grossMinor: $this->toMinor($netTotal->plus($taxTotal), $digits),
        );
    }

    private function toMinor(BigDecimal $amount, int $digits): int
    {
        return $amount->toScale($digits)->getUnscaledValue()->toInt();
    }
}
