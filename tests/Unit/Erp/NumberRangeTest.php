<?php

declare(strict_types=1);

namespace App\Tests\Unit\Erp;

use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\NumberRangeResetPolicy;
use App\Entity\NumberRange;
use App\Erp\NumberFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NumberRangeTest extends TestCase
{
    public function testFormatsTokensAndPadsCounter(): void
    {
        $date = new \DateTimeImmutable('2027-03-04');
        self::assertSame('RE-2027-00042', NumberFormatter::format('RE-{YYYY}-{#####}', $date, 42));
        self::assertSame('27/03-7', NumberFormatter::format('{YY}/{MM}-{#}', $date, 7));
        self::assertSame('A123456', NumberFormatter::format('A{###}', $date, 123456), 'padding never cuts');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPatterns(): iterable
    {
        yield 'no counter' => ['RE-{YYYY}'];
        yield 'two counters' => ['{##}-{###}'];
        yield 'unknown token' => ['RE-{DD}-{####}'];
        yield 'stray brace' => ['RE-{####}}'];
        yield 'space' => ['RE {####}'];
        yield 'umlaut' => ['RÜ-{####}'];
    }

    #[DataProvider('invalidPatterns')]
    public function testRejectsInvalidPatterns(string $pattern): void
    {
        self::assertNotNull(NumberFormatter::validate($pattern));
    }

    public function testAcceptsDefaultPatterns(): void
    {
        foreach (BusinessDocumentType::cases() as $type) {
            self::assertNull(NumberFormatter::validate($type->defaultPattern()), $type->value);
        }
    }

    public function testCountsOnWithinPeriod(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Yearly);
        self::assertSame('RE-2027-00001', $range->take(new \DateTimeImmutable('2027-01-05')));
        self::assertSame('RE-2027-00002', $range->take(new \DateTimeImmutable('2027-06-30')));
        self::assertSame(3, $range->getNextNumber());
        self::assertSame('2027', $range->getCurrentPeriod());
    }

    public function testYearlyResetStartsAgain(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Yearly);
        $range->take(new \DateTimeImmutable('2027-12-31'));
        $range->take(new \DateTimeImmutable('2027-12-31'));
        self::assertSame('RE-2028-00001', $range->take(new \DateTimeImmutable('2028-01-01')));
    }

    public function testMonthlyReset(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Monthly, 'RE-{YYYY}{MM}-{###}');
        $range->take(new \DateTimeImmutable('2027-03-31'));
        self::assertSame('RE-202704-001', $range->take(new \DateTimeImmutable('2027-04-01')));
    }

    public function testNeverResetKeepsCounting(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Never, 'K-{######}');
        $range->take(new \DateTimeImmutable('2027-12-31'));
        self::assertSame('K-000002', $range->take(new \DateTimeImmutable('2028-01-02')));
    }

    public function testStartNumberAppliesAfterReset(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Yearly)->setStartNumber(1000);
        self::assertSame('RE-2027-01000', $range->take(new \DateTimeImmutable('2027-01-02')));
    }

    public function testDateInEarlierPeriodIsRefused(): void
    {
        $range = $this->range(NumberRangeResetPolicy::Yearly);
        $range->take(new \DateTimeImmutable('2028-01-02'));

        $this->expectException(\DomainException::class);
        $range->take(new \DateTimeImmutable('2027-12-30'));
    }

    private function range(NumberRangeResetPolicy $policy, string $pattern = 'RE-{YYYY}-{#####}'): NumberRange
    {
        return (new NumberRange())
            ->setDocumentType(BusinessDocumentType::Invoice)
            ->setPattern($pattern)
            ->setResetPolicy($policy);
    }
}
