<?php

declare(strict_types=1);

namespace App\Tests\Unit\Erp;

use App\Entity\Enum\TaxCategory;
use App\Erp\Money\TaxLine;
use App\Erp\Money\TotalsCalculator;
use PHPUnit\Framework\TestCase;

final class TotalsCalculatorTest extends TestCase
{
    public function testLineRoundingAndTaxPerRate(): void
    {
        $totals = (new TotalsCalculator())->calculate('eur', [
            new TaxLine('3', '19.9900', '19', TaxCategory::Standard),   // 59.97
            new TaxLine('2.5', '4.1250', '7', TaxCategory::Reduced),    // 10.3125 → 10.31
            new TaxLine('1', '0.0050', '19', TaxCategory::Standard),    // 0.005 → 0.01 (half up)
        ]);

        self::assertSame('EUR', $totals->currency);
        self::assertSame([5997, 1031, 1], $totals->lineNetMinor);
        self::assertSame(5998 + 1031, $totals->netMinor);
        self::assertCount(2, $totals->taxBreakdown);
        self::assertSame(['category' => TaxCategory::Standard, 'ratePercent' => '19.00', 'netMinor' => 5998, 'taxMinor' => 1140], $totals->taxBreakdown[0]);
        self::assertSame(['category' => TaxCategory::Reduced, 'ratePercent' => '7.00', 'netMinor' => 1031, 'taxMinor' => 72], $totals->taxBreakdown[1]);
        self::assertSame(1140 + 72, $totals->taxMinor);
        self::assertSame($totals->netMinor + $totals->taxMinor, $totals->grossMinor);
    }

    public function testTaxIsRoundedOnTheSumNotPerLine(): void
    {
        // 10 × 0.10 € at 19 %: per line 0.019 → 0.02 each = 0.20; on the sum 1.00 × 19 % = 0.19.
        $lines = array_fill(0, 10, new TaxLine('1', '0.10', '19', TaxCategory::Standard));
        $totals = (new TotalsCalculator())->calculate('EUR', $lines);

        self::assertSame(100, $totals->netMinor);
        self::assertSame(19, $totals->taxMinor);
    }

    public function testSameRateDifferentCategoryStaysSeparate(): void
    {
        $totals = (new TotalsCalculator())->calculate('EUR', [
            new TaxLine('1', '100', '0', TaxCategory::IntraCommunity),
            new TaxLine('1', '50', '0', TaxCategory::Export),
        ]);

        self::assertCount(2, $totals->taxBreakdown, 'e-invoices list K and G separately');
        self::assertSame(0, $totals->taxMinor);
        self::assertSame(15000, $totals->grossMinor);
    }

    public function testSwissRates(): void
    {
        $totals = (new TotalsCalculator())->calculate('CHF', [
            new TaxLine('1', '1234.55', '8.1', TaxCategory::Standard),
        ]);

        self::assertSame('8.10', $totals->taxBreakdown[0]['ratePercent']);
        self::assertSame(10000, $totals->taxMinor); // 1234.55 × 8.1 % = 99.99855 → 100.00
    }

    public function testCreditLinesReduceTheTotal(): void
    {
        $totals = (new TotalsCalculator())->calculate('EUR', [
            new TaxLine('2', '50', '19', TaxCategory::Standard),
            new TaxLine('-1', '50', '19', TaxCategory::Standard),
        ]);

        self::assertSame([10000, -5000], $totals->lineNetMinor);
        self::assertSame(950, $totals->taxMinor);
    }

    public function testEmptyDocument(): void
    {
        $totals = (new TotalsCalculator())->calculate('EUR', []);
        self::assertSame([0, 0, 0, []], [$totals->netMinor, $totals->taxMinor, $totals->grossMinor, $totals->taxBreakdown]);
    }

    public function testNoFloatsReachTheResult(): void
    {
        // 0.1 + 0.2 style traps: 3 × 0.1 must be exactly 0.30.
        $totals = (new TotalsCalculator())->calculate('EUR', [new TaxLine('3', '0.1', '19', TaxCategory::Standard)]);
        self::assertSame(30, $totals->netMinor);
    }
}
