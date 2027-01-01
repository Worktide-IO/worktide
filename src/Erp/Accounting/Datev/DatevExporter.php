<?php

declare(strict_types=1);

namespace App\Erp\Accounting\Datev;

use App\Entity\AccountingExport;
use App\Entity\AccountingExportSettings;
use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\DomainEventLog;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\Enum\PaymentMethod;
use App\Entity\Payment;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Accounting\AccountingExporter;
use App\Erp\Accounting\ExportPlan;
use App\Erp\Pdf\PdfUnavailableException;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * DATEV export (E4d): a booking batch (EXTF) plus the document PDFs with
 * document.xml in one ZIP.
 *
 * Bookings, all in the base currency:
 *  - invoice, credit note, cancellation, dunning notice with a fee: one line
 *    per tax rate, debtor against the revenue account of the tax code,
 *    gross — debit for what the customer owes, credit for what he is owed;
 *  - a dunning notice cancelled after it was exported: the same lines
 *    reversed, on the day of the cancellation;
 *  - a payment: money account against debtor, one line per allocation
 *    (Belegfeld 1 = document number, DATEV matches the open item), the rest
 *    as one line without document. Offsets move nothing and are left out;
 *    a payment without customer waits until it has one.
 *
 * Only what lies in the period and was not exported before; dates outside
 * the period would be refused by the DATEV import.
 */
final class DatevExporter implements AccountingExporter
{
    private const array DOCUMENT_TYPES = [T::Invoice, T::CreditNote, T::Cancellation, T::DunningNotice];
    private const array LABELS = [
        'invoice' => 'Rechnung',
        'credit_note' => 'Gutschrift',
        'cancellation' => 'Storno',
        'dunning_notice' => 'Mahngebühr',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BusinessDocumentPdf $pdf,
        #[Autowire(service: 'file_storage.filesystem')]
        private readonly FilesystemOperator $storage,
    ) {}

    public function format(): string
    {
        return 'datev';
    }

    public function plan(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to): ExportPlan
    {
        $plan = new ExportPlan();
        $settings = $this->settings($ws);
        $base = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $ws])?->getBaseCurrency() ?? 'EUR';

        if ($settings === null || $settings->getConsultantNumber() === null || $settings->getClientNumber() === null) {
            $plan->problem('Enter the DATEV consultant and client number in the export settings.');
        }
        if ($to < $from) {
            $plan->problem('The period ends before it starts.');

            return $plan;
        }
        [$fyStart, $fyEnd] = self::fiscalYear($from, $settings?->getFiscalYearStartMonth() ?? 1);
        if ($to > $fyEnd) {
            $plan->problem('A DATEV batch covers one fiscal year; end the period by {{ date }} at the latest.', ['{{ date }}' => $fyEnd->format('d.m.Y')]);
        }
        $settings ??= new AccountingExportSettings();
        $period = ['ws' => $ws, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];

        /** @var list<BusinessDocument> $docs */
        $docs = $this->em->createQuery(
            'SELECT d, c FROM App\Entity\BusinessDocument d LEFT JOIN d.customer c
             WHERE d.workspace = :ws AND d.type IN (:types) AND d.status IN (:booked) AND d.exportedAt IS NULL
               AND d.grossMinor <> 0 AND d.documentDate BETWEEN :from AND :to
             ORDER BY d.documentDate ASC, d.number ASC'
        )->setParameters($period + ['types' => self::DOCUMENT_TYPES, 'booked' => [BusinessDocumentStatus::Posted, BusinessDocumentStatus::Cancelled]])->getResult();

        $missing = [];
        foreach ($docs as $doc) {
            if ($doc->getType() === T::DunningNotice && $doc->getStatus() === BusinessDocumentStatus::Cancelled) {
                // Cancelled before anyone booked it: nothing to book, nothing to reverse.
                $plan->settled[] = $doc;
                continue;
            }
            if ($doc->getCurrency() !== $base) {
                $plan->problem('{{ number }} is in {{ currency }}; the DATEV export books {{ base }} only so far.', ['{{ number }}' => (string) $doc->getNumber(), '{{ currency }}' => (string) $doc->getCurrency(), '{{ base }}' => $base]);
                continue;
            }
            $lines = $this->documentLines($doc, $settings, $missing);
            if ($lines === null) {
                continue;
            }
            array_push($plan->bookings, ...$lines);
            $plan->documents[] = $doc;
        }

        /** @var list<BusinessDocument> $reversals */
        $reversals = $this->em->createQuery(
            'SELECT d FROM App\Entity\BusinessDocument d
             WHERE d.workspace = :ws AND d.type = :dunning AND d.status = :cancelled AND d.exportedAt IS NOT NULL
               AND d.exportedCancellationAt IS NULL AND d.cancelledAt BETWEEN :from AND :toEnd
             ORDER BY d.cancelledAt ASC'
        )->setParameters(['ws' => $ws, 'dunning' => T::DunningNotice, 'cancelled' => BusinessDocumentStatus::Cancelled, 'from' => $from, 'toEnd' => $to->setTime(23, 59, 59)])->getResult();
        foreach ($reversals as $doc) {
            $day = (new \DateTimeImmutable($doc->getCancelledAt()->format('Y-m-d')));
            $lines = $this->documentLines($doc, $settings, $missing, $day);
            if ($lines !== null) {
                array_push($plan->bookings, ...$lines);
                $plan->reversals[] = $doc;
            }
        }
        foreach ($missing as $code => $numbers) {
            $plan->problem('Tax code {{ code }} has no revenue account (used by {{ numbers }}).', ['{{ code }}' => $code, '{{ numbers }}' => implode(', ', \array_slice(array_unique($numbers), 0, 5))]);
        }

        /** @var list<Payment> $payments */
        $payments = $this->em->createQuery(
            'SELECT p, c FROM App\Entity\Payment p LEFT JOIN p.customer c
             WHERE p.workspace = :ws AND p.exportedAt IS NULL AND p.method <> :offset AND p.receivedOn BETWEEN :from AND :to
             ORDER BY p.receivedOn ASC'
        )->setParameters($period + ['offset' => PaymentMethod::Offset])->getResult();
        $parked = 0;
        foreach ($payments as $payment) {
            if ($payment->getCustomer() === null) {
                ++$parked;
                continue;
            }
            if ($payment->getCurrency() !== $base) {
                $plan->problem('A payment of {{ date }} is in {{ currency }}; the DATEV export books {{ base }} only so far.', ['{{ date }}' => $payment->getReceivedOn()->format('d.m.Y'), '{{ currency }}' => $payment->getCurrency(), '{{ base }}' => $base]);
                continue;
            }
            array_push($plan->bookings, ...$this->paymentLines($payment, $settings));
            $plan->payments[] = $payment;
        }
        if ($parked > 0) {
            $plan->note('{{ count }} payments without customer wait for a later export.', ['{{ count }}' => (string) $parked]);
        }

        $earlier = (int) $this->em->createQuery(
            'SELECT COUNT(d.id) FROM App\Entity\BusinessDocument d
             WHERE d.workspace = :ws AND d.type IN (:types) AND d.status IN (:booked) AND d.exportedAt IS NULL AND d.grossMinor <> 0 AND d.documentDate < :from'
        )->setParameters(['ws' => $ws, 'from' => $from->format('Y-m-d'), 'types' => self::DOCUMENT_TYPES, 'booked' => [BusinessDocumentStatus::Posted, BusinessDocumentStatus::Cancelled]])->getSingleScalarResult();
        if ($earlier > 0) {
            $plan->note('{{ count }} earlier documents have not been exported yet; export their period first.', ['{{ count }}' => (string) $earlier]);
        }

        return $plan;
    }

    public function export(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, User $by): AccountingExport
    {
        $plan = $this->plan($ws, $from, $to);
        if ($plan->problems !== []) {
            throw new DocumentRuleException($plan->problems[0]['message'], $plan->problems[0]['parameters']);
        }
        if ($plan->isEmpty()) {
            throw new DocumentRuleException('There is nothing to export in this period.', conflict: true);
        }
        $settings = $this->settings($ws) ?? throw new DocumentRuleException('Enter the DATEV consultant and client number in the export settings.');
        $now = new \DateTimeImmutable();
        $label = sprintf('Worktide %s–%s', $from->format('d.m.y'), $to->format('d.m.y'));

        // The images first: a missing PDF service must not leave a half export behind.
        $files = [];
        foreach ($plan->documents as $doc) {
            try {
                $files[] = ['guid' => self::guid($doc), 'file' => self::fileName($doc), 'bytes' => $this->pdf->pdf($doc)];
            } catch (PdfUnavailableException) {
                throw new DocumentRuleException('The PDF of {{ number }} could not be created; try the export again later.', ['{{ number }}' => (string) $doc->getNumber()]);
            }
        }

        $csv = ExtfWriter::write([
            'consultant' => (int) $settings->getConsultantNumber(),
            'client' => (int) $settings->getClientNumber(),
            'fiscalYearStart' => self::fiscalYear($from, $settings->getFiscalYearStartMonth())[0],
            'accountLength' => $settings->getAccountLength(),
            'from' => $from,
            'to' => $to,
            'label' => $label,
            'locked' => $settings->isLockBookings(),
            'currency' => $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $ws])?->getBaseCurrency() ?? 'EUR',
            'chart' => $settings->getChart(),
            'exportedBy' => $by->getFullName(),
            'createdAt' => $now,
        ], $plan->bookings);

        $export = new AccountingExport($ws, 'datev', $from, $to);
        $export->setCreatedByUser($by);
        $this->em->persist($export); // assigns the id the file path is named after
        $name = sprintf('DATEV_%s_%s', $from->format('Ymd'), $to->format('Ymd'));
        $zipPath = tempnam(sys_get_temp_dir(), 'datev');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('EXTF_Buchungsstapel_' . $from->format('Ymd') . '_' . $to->format('Ymd') . '.csv', $csv);
        if ($files !== []) {
            $zip->addFromString('document.xml', DocumentXmlWriter::write(array_map(static fn (array $f) => ['guid' => $f['guid'], 'file' => $f['file']], $files), $now, $label));
            foreach ($files as $f) {
                $zip->addFromString($f['file'], $f['bytes']);
            }
        }
        $zip->close();
        $bytes = (string) file_get_contents($zipPath);
        unlink($zipPath);

        $path = sprintf('%s/erp/exports/%s.zip', $ws->getId()->toRfc4122(), $export->getId()->toRfc4122());
        $this->storage->write($path, $bytes);

        $items = [
            'documents' => array_map(static fn (BusinessDocument $d) => $d->getId()->toRfc4122(), [...$plan->documents, ...$plan->settled]),
            'reversals' => array_map(static fn (BusinessDocument $d) => $d->getId()->toRfc4122(), $plan->reversals),
            'payments' => array_map(static fn (Payment $p) => $p->getId()->toRfc4122(), $plan->payments),
        ];
        $export->complete($name . '.zip', $path, hash('sha256', $bytes), \count($plan->bookings), $items);

        $this->em->wrapInTransaction(function () use ($plan, $export, $now, $ws, $by, $from, $to): void {
            foreach ([...$plan->documents, ...$plan->settled] as $doc) {
                $doc->markExported($now);
                if ($doc->getStatus() === BusinessDocumentStatus::Cancelled && $doc->getType() === T::DunningNotice) {
                    $doc->markCancellationExported($now);
                }
            }
            foreach ($plan->reversals as $doc) {
                $doc->markCancellationExported($now);
            }
            foreach ($plan->payments as $payment) {
                $payment->markExported($now);
            }
            $this->em->persist(new DomainEventLog('accounting.exported', 'AccountingExport', $export->getId(), $ws, $by, [
                'format' => 'datev',
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'documents' => $export->getDocumentCount(),
                'payments' => $export->getPaymentCount(),
                'rows' => $export->getRowCount(),
            ]));
        });

        return $export;
    }

    public function delete(AccountingExport $export, User $by): void
    {
        // Newest first: a later export may build on this one (a dunning fee it booked is reversed there).
        $newest = $this->em->createQuery('SELECT e FROM App\Entity\AccountingExport e WHERE e.workspace = :ws ORDER BY e.createdAt DESC, e.id DESC')
            ->setParameter('ws', $export->getWorkspace())->setMaxResults(1)->getOneOrNullResult();
        if ($newest !== $export) {
            throw new DocumentRuleException('Only the newest export can be deleted; delete the later ones first.', conflict: true);
        }
        $items = $export->getItems();
        $this->em->wrapInTransaction(function () use ($export, $items, $by): void {
            $find = fn (string $class, array $ids): array => $ids === [] ? [] : $this->em->getRepository($class)->findBy(['id' => $ids, 'workspace' => $export->getWorkspace()]);
            foreach ($find(BusinessDocument::class, $items['documents']) as $doc) {
                $doc->markExported(null);
                $doc->markCancellationExported(null);
            }
            foreach ($find(BusinessDocument::class, $items['reversals']) as $doc) {
                $doc->markCancellationExported(null);
            }
            foreach ($find(Payment::class, $items['payments']) as $payment) {
                $payment->markExported(null);
            }
            $this->em->persist(new DomainEventLog('accounting.export_deleted', 'AccountingExport', $export->getId(), $export->getWorkspace(), $by, [
                'format' => $export->getFormat(),
                'from' => $export->getPeriodFrom()->format('Y-m-d'),
                'to' => $export->getPeriodTo()->format('Y-m-d'),
            ]));
            $this->em->remove($export);
        });
        if ($this->storage->fileExists($export->getFilePath())) {
            $this->storage->delete($export->getFilePath());
        }
    }

    /**
     * @param array<string, list<string>> $missing tax code → document numbers, filled for the problem list
     *
     * @return list<DatevBooking>|null null when a revenue account is missing
     */
    private function documentLines(BusinessDocument $doc, AccountingExportSettings $settings, array &$missing, ?\DateTimeImmutable $reversedOn = null): ?array
    {
        $debtor = self::debtor($doc->getCustomer(), $settings);
        $sign = $doc->getType() === T::CreditNote ? -1 : 1;
        if ($reversedOn !== null) {
            $sign = -$sign;
        }
        $label = ($reversedOn !== null ? 'Storno ' : '') . self::LABELS[$doc->getType()->value] . ' ' . $doc->getNumber() . ' ' . ($doc->getCustomer()?->getName() ?? '');
        $accounts = $settings->getRevenueAccounts();
        $out = [];
        $ok = true;
        foreach ($doc->getTaxBreakdown() as $row) {
            $taxCode = $this->taxCodeOf($doc, (string) $row['category'], (string) $row['ratePercent']);
            $code = $taxCode?->getCode();
            $account = $code !== null ? ($accounts[$code] ?? null) : null;
            if ($account === null) {
                $missing[$code ?? (string) $row['category']][] = (string) $doc->getNumber();
                $ok = false;
                continue;
            }
            $amount = $sign * ((int) $row['netMinor'] + (int) $row['taxMinor']);
            if ($amount === 0) {
                continue;
            }
            $out[] = new DatevBooking(
                amountMinor: abs($amount),
                debit: $amount > 0,
                currency: (string) $doc->getCurrency(),
                account: $debtor,
                contraAccount: $account,
                date: $reversedOn ?? $doc->getDocumentDate(),
                reference: (string) $doc->getNumber(),
                text: $label,
                // Only for accounts that are no automatic accounts; the tax code carries it (ERP settings).
                buKey: $taxCode?->getAccountingKey(),
                documentGuid: $reversedOn === null ? self::guid($doc) : null,
                dueDate: $reversedOn === null && \in_array($doc->getType(), [T::Invoice, T::DunningNotice], true) ? $doc->getDueDate() : null,
                serviceDate: $reversedOn === null ? $doc->getServiceDate() : null,
            );
        }

        return $ok ? $out : null;
    }

    /** @return list<DatevBooking> */
    private function paymentLines(Payment $payment, AccountingExportSettings $settings): array
    {
        $money = $payment->getMethod() === PaymentMethod::Cash ? $settings->getCashAccount() : $settings->getBankAccount();
        $debtor = self::debtor($payment->getCustomer(), $settings);
        $text = trim('Zahlung ' . ($payment->getPayerName() ?? $payment->getCustomer()?->getName() ?? ''));
        $line = static fn (int $amount, string $reference): DatevBooking => new DatevBooking(
            amountMinor: abs($amount),
            debit: $amount > 0,
            currency: $payment->getCurrency(),
            account: $money,
            contraAccount: $debtor,
            date: $payment->getReceivedOn(),
            reference: $reference,
            text: $text,
        );
        $out = [];
        $allocated = 0;
        foreach ($payment->getAllocations() as $a) {
            $allocated += $a->getAmountMinor();
            if ($a->getAmountMinor() !== 0) {
                $out[] = $line($a->getAmountMinor(), (string) $a->getDocument()->getNumber());
            }
        }
        $rest = $payment->getAmountMinor() - $allocated;
        if ($rest !== 0) {
            $out[] = $line($rest, (string) ($payment->getReference() ?? ''));
        }

        return $out;
    }

    private function taxCodeOf(BusinessDocument $doc, string $category, string $rate): ?TaxCode
    {
        foreach ($doc->getLines() as $l) {
            if (!$l->isItem() || $l->getTaxCode() === null) {
                continue;
            }
            $lineCategory = ($l->getTaxCategory() ?? $l->getTaxCode()->getCategory())->value;
            if ($lineCategory === $category && abs((float) ($l->getTaxRatePercent() ?? $l->getTaxCode()->getRatePercent()) - (float) $rate) < 0.001) {
                return $l->getTaxCode();
            }
        }

        return null;
    }

    private function settings(Workspace $ws): ?AccountingExportSettings
    {
        return $this->em->getRepository(AccountingExportSettings::class)->findOneBy(['workspace' => $ws]);
    }

    private static function debtor(?Customer $customer, AccountingExportSettings $settings): string
    {
        $number = preg_replace('/\s+/', '', (string) $customer?->getCustomerNumber());
        if ($settings->isDebtorFromCustomerNumber() && AccountingExportSettings::isDebtor((string) $number, $settings->getAccountLength())) {
            return (string) $number;
        }

        return $settings->getCollectiveDebtor();
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} first and last day of the fiscal year that holds $day */
    public static function fiscalYear(\DateTimeImmutable $day, int $startMonth): array
    {
        $year = (int) $day->format('Y');
        if ((int) $day->format('n') < $startMonth) {
            --$year;
        }
        $start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $startMonth));

        return [$start, $start->modify('+1 year -1 day')];
    }

    private static function guid(BusinessDocument $doc): string
    {
        return strtoupper($doc->getId()->toRfc4122());
    }

    private static function fileName(BusinessDocument $doc): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $doc->getNumber()) . '.pdf';
    }
}
