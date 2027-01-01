<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\BillingRun;
use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentLineType;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Carries out a billing run: one draft invoice per chosen customer, time
 * entries linked to their lines, subscription lines marked with their
 * period — all in one transaction, re-planned under row locks so two runs
 * started at the same time cannot bill the same entry twice.
 *
 * Nothing is posted: the drafts are checked and posted one by one, which is
 * when the entries become billed ({@see BilledTimeEntries}).
 */
final class BillingRunExecutor
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BillingPlanner $planner,
        private readonly BilledTimeEntries $billed,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @param list<string> $customerIds the customers picked in the preview
     *
     * @return array{run: BillingRun, documents: list<BusinessDocument>}
     */
    public function execute(Workspace $ws, \DateTimeImmutable $from, \DateTimeImmutable $to, int $roundingMinutes, string $detail, array $customerIds, ?User $by): array
    {
        return $this->em->wrapInTransaction(function () use ($ws, $from, $to, $roundingMinutes, $detail, $customerIds, $by): array {
            $plan = $this->planner->plan($ws, $from, $to, $roundingMinutes, $detail, $customerIds, lock: true);

            $run = new BillingRun($ws, $from, $to, ['roundingMinutes' => $roundingMinutes, 'detail' => $detail]);
            $run->setCreatedByUser($by);
            $this->em->persist($run);

            $documents = [];
            $entries = 0;
            $subscriptions = 0;
            foreach ($plan['bills'] as $bill) {
                if (!$bill->isBillable()) {
                    continue;
                }
                $doc = (new BusinessDocument())
                    ->setType(BusinessDocumentType::Invoice)
                    ->setCustomer($bill->customer)
                    ->setServicePeriodStart($from)
                    ->setServiceDate($to)
                    ->setSubject($this->text('billing.subject', ['%from%' => $from->format('d.m.Y'), '%to%' => $to->format('d.m.Y')]))
                    ->setBillingRun($run);
                $doc->setWorkspace($ws);
                $doc->setCreatedByUser($by);

                $position = 0;
                $headings = $bill->timeLines !== [] && $bill->subscriptionLines !== [];
                foreach (['billing.heading_time' => $bill->timeLines, 'billing.heading_subscriptions' => $bill->subscriptionLines] as $heading => $lines) {
                    if ($lines === []) {
                        continue;
                    }
                    if ($headings) {
                        $this->line($doc, $position++)->setLineType(BusinessDocumentLineType::Text)->setName($this->text($heading));
                    }
                    foreach ($lines as $planned) {
                        $line = $this->line($doc, $position++)
                            ->setName($planned->name)
                            ->setDescription($planned->description)
                            ->setQuantity($planned->quantity)
                            ->setUnit($planned->unit)
                            ->setUnitPriceNet($planned->unitPriceNet())
                            ->setTaxCode($bill->taxCode);
                        foreach ($planned->timeEntries as $entry) {
                            $entry->setInvoiceLine($line);
                            ++$entries;
                        }
                        if ($planned->assignment !== null) {
                            $line->billSubscription($planned->assignment, $planned->periodStart, $planned->periodEnd);
                            ++$subscriptions;
                        }
                    }
                }
                $this->em->persist($doc);
                $documents[] = $doc;
            }
            if ($documents === []) {
                throw new DocumentRuleException('There is nothing to bill for the chosen customers in this period.', conflict: true);
            }
            $run->record(\count($documents), $entries, $subscriptions);
            $this->em->flush();

            return ['run' => $run, 'documents' => $documents];
        });
    }

    /**
     * Deletes the drafts of a run that are still drafts — their entries and
     * subscription periods are open again. Posted invoices stay.
     *
     * @return array{deleted: int, kept: int}
     */
    public function rollback(BillingRun $run, ?User $by): array
    {
        if ($run->getRolledBackAt() !== null) {
            throw new DocumentRuleException('This billing run was already rolled back.', conflict: true);
        }

        return $this->em->wrapInTransaction(function () use ($run, $by): array {
            $documents = $this->em->getRepository(BusinessDocument::class)->findBy(['billingRun' => $run]);
            $deleted = 0;
            $kept = 0;
            foreach ($documents as $doc) {
                if ($doc->getStatus() !== BusinessDocumentStatus::Draft) {
                    ++$kept;
                    continue;
                }
                $this->billed->detach($doc);
                $this->em->remove($doc);
                ++$deleted;
            }
            $run->markRolledBack($by, new \DateTimeImmutable());
            $this->em->flush();

            return ['deleted' => $deleted, 'kept' => $kept];
        });
    }

    private function line(BusinessDocument $doc, int $position): BusinessDocumentLine
    {
        $line = (new BusinessDocumentLine())->setDocument($doc)->setPosition($position);
        $doc->getLines()->add($line);

        return $line;
    }

    /** @param array<string, string> $params */
    private function text(string $key, array $params = []): string
    {
        return $this->translator->trans($key, $params, 'documents', BusinessDocumentPdf::DOCUMENT_LOCALE);
    }
}
