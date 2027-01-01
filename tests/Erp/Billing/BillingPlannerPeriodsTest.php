<?php

declare(strict_types=1);

namespace App\Tests\Erp\Billing;

use App\Entity\Enum\BillingCycle;
use App\Entity\Enum\SubscriptionStatus;
use App\Entity\ServiceAssignment;
use App\Entity\ServiceVersion;
use App\Erp\Billing\BillingPlanner;
use PHPUnit\Framework\TestCase;

final class BillingPlannerPeriodsTest extends TestCase
{
    public function testMonthlyFromTheMonthEndDoesNotDrift(): void
    {
        $a = self::assignment(BillingCycle::Monthly, '2027-01-31');
        self::assertSame(
            [['2027-01-31', '2027-02-27'], ['2027-02-28', '2027-03-30'], ['2027-03-31', '2027-04-29']],
            self::fmt(BillingPlanner::periods($a, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-03-31'))),
            'each start computed from the origin: 31 Jan, 28 Feb, 31 Mar',
        );
    }

    public function testOnlyPeriodsStartingInTheRange(): void
    {
        $a = self::assignment(BillingCycle::Quarterly, '2026-02-15');
        self::assertSame([['2026-11-15', '2027-02-14']], self::fmt(BillingPlanner::periods($a, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-12-31'))));
        self::assertSame([], self::fmt(BillingPlanner::periods($a, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'))));
    }

    public function testCancelledBillsUpToItsEndPausedAndTrialNot(): void
    {
        $a = self::assignment(BillingCycle::Monthly, '2026-01-01')->setStatus(SubscriptionStatus::Cancelled)->setEndedOn(new \DateTimeImmutable('2026-11-30'));
        self::assertSame([['2026-11-01', '2026-11-30']], self::fmt(BillingPlanner::periods($a, new \DateTimeImmutable('2026-10-15'), new \DateTimeImmutable('2026-12-31'))));
        foreach ([SubscriptionStatus::Paused, SubscriptionStatus::Trial] as $status) {
            $b = self::assignment(BillingCycle::Monthly, '2026-01-01')->setStatus($status);
            self::assertSame([], BillingPlanner::periods($b, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31')), $status->value);
        }
    }

    public function testOnceBillsItsStartDay(): void
    {
        $a = self::assignment(BillingCycle::Once, '2026-12-05');
        self::assertSame([['2026-12-05', '2026-12-05']], self::fmt(BillingPlanner::periods($a, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'))));
        self::assertSame([], BillingPlanner::periods($a, new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-31')));
    }

    public function testRounding(): void
    {
        self::assertSame([20, 30, 30, 45, 24], [BillingPlanner::rounded(20, 0), BillingPlanner::rounded(20, 15), BillingPlanner::rounded(30, 15), BillingPlanner::rounded(31, 15), BillingPlanner::rounded(19, 6)]);
    }

    private static function assignment(BillingCycle $cycle, string $started): ServiceAssignment
    {
        $v = (new ServiceVersion())->setBillingCycle($cycle);

        return (new ServiceAssignment())->setServiceVersion($v)->setStartedOn(new \DateTimeImmutable($started));
    }

    /**
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $periods
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function fmt(array $periods): array
    {
        return array_map(static fn (array $p) => [$p[0]->format('Y-m-d'), $p[1]->format('Y-m-d')], $periods);
    }
}
