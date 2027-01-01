<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\SubscriptionStatus;
use App\Entity\Enum\TaxCategory;
use App\Entity\Enum\PartnerAddressType;
use App\Entity\HourlyRate;
use App\Entity\PartnerAddress;
use App\Entity\ServiceAssignment;
use App\Entity\TaxCode;
use App\Entity\TimeEntry;
use App\Entity\Workspace;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Erp\Sales\TaxDeterminer;
use App\Erp\Sales\TaxTreatment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Works out what a billing run would bill (erp-plan 2.8): per customer the
 * billable, not yet billed time of the period, priced by the hourly rates,
 * and the subscription periods that start in it and are not on an invoice
 * yet. Used for the preview and — with row locks, inside the transaction —
 * by {@see BillingRunExecutor}, so both see exactly the same rules.
 *
 * Time counts when it is billable, has a duration, is not billed, on no invoice line
 * and its project belongs to a customer. A subscription period counts when
 * it starts within the period, the assignment was active then (a cancelled
 * one up to its end date; paused and trial ones not) and no invoice that is
 * not cancelled bills that period already. Periods before the run's start
 * are never picked up — a run does not bill history nobody asked for.
 */
final class BillingPlanner
{
    public const array ROUNDING = [0, 5, 6, 10, 15, 30];
    public const string DETAIL_GROUPED = 'grouped';
    public const string DETAIL_ENTRIES = 'entries';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TaxDeterminer $taxes,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @param list<string>|null $customerIds RFC 4122; null = all customers
     *
     * @return array{bills: list<CustomerBill>, unassignedCount: int, unassignedMinutes: int}
     */
    public function plan(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, int $roundingMinutes, string $detail, ?array $customerIds = null, bool $lock = false): array
    {
        $from = $from->setTime(0, 0);
        $to = $to->setTime(0, 0);
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $ws]);
        $resolver = new HourlyRateResolver($this->em->getRepository(HourlyRate::class)->findBy(['workspace' => $ws]));

        /** @var array<string, CustomerBill> $bills */
        $bills = [];
        $bill = function (Customer $customer) use (&$bills, $seller, $to): CustomerBill {
            $key = $customer->getId()->toRfc4122();
            if (!isset($bills[$key])) {
                $bills[$key] = new CustomerBill($customer, $this->currency($customer, $seller), $this->taxCode($customer, $seller, $to));
            }

            return $bills[$key];
        };

        [$entries, $unassignedCount, $unassignedMinutes] = $this->timeEntries($ws, $from, $to, $customerIds, $lock);
        $groups = [];
        foreach ($entries as $entry) {
            $customer = $entry->getProject()?->getCustomer();
            \assert($customer !== null);
            $target = $bill($customer);
            $minutes = self::rounded($entry->getDurationMinutes(), $roundingMinutes);
            $rate = $resolver->resolve($entry, $customer);
            if ($rate === null) {
                $target->warn('no_rate', $minutes);
                continue;
            }
            if ($rate->getCurrency() !== $target->currency) {
                $target->warn('currency_mismatch', $minutes);
                continue;
            }
            $key = $detail === self::DETAIL_ENTRIES
                ? $entry->getId()->toRfc4122()
                : implode('|', [$customer->getId()->toRfc4122(), $entry->getProject()->getId()->toRfc4122(), $entry->getTypeOfWork()?->getId()?->toRfc4122(), $rate->getRateMinor()]);
            $groups[$key] ??= ['bill' => $target, 'entries' => [], 'minutes' => 0, 'rate' => $rate->getRateMinor(), 'sample' => $entry];
            $groups[$key]['entries'][] = $entry;
            $groups[$key]['minutes'] += $minutes;
        }
        foreach ($groups as $group) {
            /** @var TimeEntry $sample */
            $sample = $group['sample'];
            $hours = BigDecimal::of($group['minutes'])->dividedBy(60, 4, RoundingMode::HalfUp);
            $project = $sample->getProject()?->getName() ?? '';
            $type = $sample->getTypeOfWork()?->getName();
            if ($detail === self::DETAIL_ENTRIES) {
                $name = $sample->getStartsAt()->format('d.m.Y') . ' · ' . $project . ($type !== null ? ' – ' . $type : '');
                $description = trim(($sample->getNote() ?? '') . "\n" . $sample->getUser()->getFullName());
            } else {
                $name = $project . ($type !== null ? ' – ' . $type : '');
                $description = null;
            }
            $group['bill']->addTime(new PlannedLine(
                kind: PlannedLine::TIME,
                name: mb_substr($name, 0, 255),
                description: $description,
                quantity: (string) $hours,
                unit: 'HUR',
                unitPriceMinor: $group['rate'],
                netMinor: $hours->multipliedBy($group['rate'])->toScale(0, RoundingMode::HalfUp)->toInt(),
                minutes: $group['minutes'],
                timeEntries: $group['entries'],
            ));
        }

        foreach ($this->duePeriods($ws, $from, $to, $customerIds, $lock) as [$assignment, $start, $end]) {
            /** @var ServiceAssignment $assignment */
            $target = $bill($assignment->getCustomer());
            $version = $assignment->getServiceVersion();
            if (strtoupper($version->getCurrency()) !== $target->currency) {
                $target->warn('currency_mismatch', 0);
                continue;
            }
            $label = $version->getService()->getName() . ($assignment->getSystem() !== null ? ' – ' . $assignment->getSystem()->getName() : '');
            $price = $assignment->getEffectivePriceCents();
            $target->addSubscription(new PlannedLine(
                kind: PlannedLine::SUBSCRIPTION,
                name: mb_substr($label, 0, 255),
                description: $this->translator->trans('billing.period', ['%from%' => $start->format('d.m.Y'), '%to%' => $end->format('d.m.Y')], 'documents', BusinessDocumentPdf::DOCUMENT_LOCALE),
                quantity: '1',
                unit: 'C62',
                unitPriceMinor: $price,
                netMinor: $price,
                assignment: $assignment,
                periodStart: $start,
                periodEnd: $end,
            ));
        }

        $list = array_values($bills);
        usort($list, static fn (CustomerBill $a, CustomerBill $b) => strcasecmp($a->customer->getName(), $b->customer->getName()));
        foreach ($list as $b) {
            $b->sortLines($detail === self::DETAIL_ENTRIES);
            if ($b->hasLines() && $this->incompleteAddress($b->customer)) {
                $b->warn('incomplete_address', 0);
            }
            if ($b->hasLines() && $b->taxCode === null) {
                $b->warn('no_tax_code', 0);
            }
        }

        return ['bills' => $list, 'unassignedCount' => $unassignedCount, 'unassignedMinutes' => $unassignedMinutes];
    }

    /** Minutes rounded up to the next multiple of $step; 0 = exact. */
    public static function rounded(int $minutes, int $step): int
    {
        return $step > 0 ? (int) (ceil($minutes / $step) * $step) : $minutes;
    }

    /**
     * Start dates of the periods of a subscription that start within
     * [$from, $to], with each period's last day.
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    public static function periods(ServiceAssignment $a, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $cycle = $a->getServiceVersion()->getBillingCycle();
        $started = $a->getStartedOn()->setTime(0, 0);
        $ended = $a->getEndedOn()?->setTime(0, 0);
        $active = match ($a->getStatus()) {
            SubscriptionStatus::Active => true,
            // Cancelled with notice: billed up to the end date.
            SubscriptionStatus::Cancelled => $ended !== null,
            SubscriptionStatus::Paused, SubscriptionStatus::Trial => false,
        };
        if (!$active) {
            return [];
        }
        if (!$cycle->isRecurring()) {
            return $started >= $from && $started <= $to && ($ended === null || $started <= $ended) ? [[$started, $started]] : [];
        }

        // Step from the start, not from the previous period's end: a
        // subscription from 31 Jan bills 31 Jan, 28 Feb (PHP month maths) … —
        // recomputing each start from the origin keeps it from drifting.
        $periods = [];
        for ($i = 0; $i < 1200; ++$i) {
            $start = self::nth($started, $cycle->dateInterval(), $i);
            if ($start > $to || ($ended !== null && $start > $ended)) {
                break;
            }
            if ($start >= $from) {
                $periods[] = [$start, self::nth($started, $cycle->dateInterval(), $i + 1)->modify('-1 day')];
            }
        }

        return $periods;
    }

    /** Origin + n × interval, clamped to the month end (31 Jan + 1 month = 28/29 Feb). */
    private static function nth(\DateTimeImmutable $origin, \DateInterval $interval, int $n): \DateTimeImmutable
    {
        $months = ($interval->y * 12 + $interval->m) * $n;
        $first = $origin->modify('first day of this month')->modify("+{$months} months");
        $day = min((int) $origin->format('j'), (int) $first->format('t'));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }

    /**
     * @param list<string>|null $customerIds
     *
     * @return array{0: list<TimeEntry>, 1: int, 2: int}
     */
    private function timeEntries(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $customerIds, bool $lock): array
    {
        $base = $this->em->createQueryBuilder()
            ->from(TimeEntry::class, 't')
            ->leftJoin('t.project', 'p')
            ->leftJoin('p.customer', 'c')
            ->where('t.workspace = :ws')
            // No endsAt is a duration-only entry (manual, imported), not a running
            // timer — those live in ActiveTimer until stopped.
            ->andWhere('t.isBillable = true AND t.isBilled = false AND t.invoiceLine IS NULL AND t.durationMinutes > 0')
            ->andWhere('t.startsAt >= :from AND t.startsAt < :until')
            ->setParameter('ws', $ws)
            ->setParameter('from', $from)
            ->setParameter('until', $to->modify('+1 day'));

        $unassigned = (clone $base)->select('COUNT(t.id) AS n, COALESCE(SUM(t.durationMinutes), 0) AS m')
            ->andWhere('c.id IS NULL')
            ->getQuery()->getSingleResult();

        $query = (clone $base)->select('t', 'p', 'c')->andWhere('c.id IS NOT NULL')->orderBy('t.startsAt', 'ASC');
        if ($customerIds !== null) {
            $query->andWhere('c.id IN (:customers)')->setParameter('customers', self::binary($customerIds), ArrayParameterType::BINARY);
        }
        $q = $query->getQuery();
        if ($lock) {
            $q->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return [$q->getResult(), (int) $unassigned['n'], (int) $unassigned['m']];
    }

    /**
     * @param list<string>|null $customerIds
     *
     * @return list<array{0: ServiceAssignment, 1: \DateTimeImmutable, 2: \DateTimeImmutable}>
     */
    private function duePeriods(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $customerIds, bool $lock): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('a', 'v', 's')
            ->from(ServiceAssignment::class, 'a')
            ->join('a.serviceVersion', 'v')
            ->join('v.service', 's')
            ->join('a.customer', 'c')
            ->where('a.workspace = :ws')
            ->andWhere('a.deletedAt IS NULL')
            ->andWhere('a.status IN (:statuses)')
            ->andWhere('a.startedOn <= :to')
            ->setParameter('ws', $ws)
            ->setParameter('statuses', [SubscriptionStatus::Active->value, SubscriptionStatus::Cancelled->value])
            ->setParameter('to', $to, 'date_immutable');
        if ($customerIds !== null) {
            $qb->andWhere('c.id IN (:customers)')->setParameter('customers', self::binary($customerIds), ArrayParameterType::BINARY);
        }
        $q = $qb->getQuery();
        if ($lock) {
            $q->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }
        /** @var list<ServiceAssignment> $assignments */
        $assignments = $q->getResult();
        if ($assignments === []) {
            return [];
        }

        $billed = [];
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(l.serviceAssignment) AS a', 'l.periodStart AS start')
            ->from(BusinessDocumentLine::class, 'l')
            ->join('l.document', 'd')
            ->where('l.serviceAssignment IN (:assignments)')
            ->andWhere('d.type = :invoice AND d.status != :cancelled')
            ->setParameter('assignments', $assignments)
            ->setParameter('invoice', BusinessDocumentType::Invoice->value)
            ->setParameter('cancelled', BusinessDocumentStatus::Cancelled->value)
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $id = \is_string($row['a']) && \strlen($row['a']) === 16 ? Uuid::fromBinary($row['a'])->toRfc4122() : (string) $row['a'];
            $billed[$id . '|' . $row['start']->format('Y-m-d')] = true;
        }

        $due = [];
        foreach ($assignments as $a) {
            foreach (self::periods($a, $from, $to) as [$start, $end]) {
                if (!isset($billed[$a->getId()->toRfc4122() . '|' . $start->format('Y-m-d')])) {
                    $due[] = [$a, $start, $end];
                }
            }
        }

        return $due;
    }

    /** Document currency as BusinessDocumentDefaults will set it. */
    private function currency(Customer $customer, ?CompanyProfile $seller): string
    {
        return strtoupper($customer->getDefaultCurrency() ?? $seller?->getBaseCurrency() ?? 'EUR');
    }

    /**
     * The tax code for service lines: the first suggestion for the customer,
     * except that a business customer in another EU country gets reverse
     * charge (services, § 13b UStG) rather than an intra-community supply
     * of goods.
     */
    private function taxCode(Customer $customer, ?CompanyProfile $seller, \DateTimeImmutable $serviceDate): ?TaxCode
    {
        if ($seller === null) {
            return null;
        }
        $probe = (new BusinessDocument())->setType(BusinessDocumentType::Invoice)->setCustomer($customer)->setServiceDate($serviceDate);
        $probe->setWorkspace($customer->getWorkspace());
        $suggestions = $this->taxes->suggestions($seller, $probe);
        if ($this->taxes->treatment($seller, $probe) === TaxTreatment::EuBusiness) {
            foreach ($suggestions as $code) {
                if ($code->getCategory() === TaxCategory::ReverseCharge) {
                    return $code;
                }
            }
        }

        return $suggestions[0] ?? null;
    }

    /** Same source as BusinessDocumentDefaults: the preferred billing address, else the customer's own. */
    private function incompleteAddress(Customer $c): bool
    {
        $billing = $this->em->getRepository(PartnerAddress::class)->findOneBy(['customer' => $c, 'type' => PartnerAddressType::Billing], ['preferred' => 'DESC']);
        $fields = $billing !== null
            ? [$billing->getAddressLine1(), $billing->getZip(), $billing->getCity(), $billing->getCountry()]
            : [$c->getAddressLine1(), $c->getZip(), $c->getCity(), $c->getCountry()];

        return \in_array(null, $fields, true) || \in_array('', $fields, true);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function binary(array $ids): array
    {
        return array_values(array_map(static fn (string $id) => Uuid::fromString($id)->toBinary(), array_filter($ids, static fn ($id) => \is_string($id) && Uuid::isValid($id))));
    }
}
