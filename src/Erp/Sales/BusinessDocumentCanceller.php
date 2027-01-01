<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\User;
use App\Entity\PaymentAllocation;
use App\Erp\Billing\BilledTimeEntries;
use App\Erp\Dunning\DunningState;
use App\Erp\Payments\ReceivableLedger;
use App\Erp\Inventory\DocumentStock;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Cancels a posted document (erp-plan 2.3, GoBD).
 *
 *  - Invoice or credit note: a cancellation document is posted that mirrors
 *    it with negated quantities and points at it (`corrects`); the original
 *    becomes "cancelled". Its number stays used — no gaps.
 *  - Quote, order, delivery note, dunning notice: marked cancelled; refused
 *    while a posted, not cancelled follow-up (e.g. the invoice of an order)
 *    exists. A cancelled dunning notice owes no fee and lowers the invoice's
 *    dunning level again.
 *
 * All in one transaction: either both documents change or none.
 */
final class BusinessDocumentCanceller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BusinessDocumentConverter $converter,
        private readonly BusinessDocumentPoster $poster,
        private readonly BilledTimeEntries $billedTime,
        private readonly ReceivableLedger $receivables,
        private readonly DunningState $dunning,
        private readonly DocumentStock $stock,
    ) {}

    /**
     * @return BusinessDocument|null the cancellation document, if one was posted
     * @throws DocumentRuleException
     */
    public function cancel(BusinessDocument $document, ?User $by): ?BusinessDocument
    {
        if ($document->isDraft()) {
            throw new DocumentRuleException('A draft is not cancelled but deleted.', conflict: true);
        }
        if ($document->getStatus() === BusinessDocumentStatus::Cancelled) {
            throw new DocumentRuleException('The document is already cancelled.', conflict: true);
        }
        if ($document->getType() === T::Cancellation) {
            throw new DocumentRuleException('A cancellation cannot be cancelled; post a new invoice instead.', conflict: true);
        }

        if (\in_array($document->getType(), [T::Invoice, T::CreditNote, T::DunningNotice], true)
            && (int) $this->em->createQuery('SELECT COUNT(a.id) FROM ' . PaymentAllocation::class . ' a WHERE a.document = :doc')
                ->setParameter('doc', $document)->getSingleScalarResult() > 0) {
            throw new DocumentRuleException('Payments are allocated to this document: remove them first.', conflict: true);
        }

        if (!\in_array($document->getType(), [T::Invoice, T::CreditNote], true)) {
            $followUps = (int) $this->em->createQuery(
                'SELECT COUNT(d.id) FROM ' . BusinessDocument::class . ' d WHERE d.source = :doc AND d.status = :posted',
            )->setParameters(['doc' => $document, 'posted' => BusinessDocumentStatus::Posted])->getSingleScalarResult();
            if ($followUps > 0) {
                throw new DocumentRuleException('Cancel the documents created from it first.', conflict: true);
            }
            // A cancelled delivery note puts its goods back (E5c).
            $this->stock->assertReversible($document);
            $this->em->wrapInTransaction(function () use ($document, $by): void {
                $document->markCancelled(new \DateTimeImmutable());
                $this->em->flush();
                $this->stock->reverse($document, $by);
                if ($document->getType() === T::DunningNotice && $document->getSource() !== null) {
                    // Its fee is no longer owed, and the invoice drops back to the level before.
                    $this->receivables->recompute($document);
                    $this->dunning->recompute($document->getSource());
                    $this->em->flush();
                }
            });

            return null;
        }

        // Goods an invoice booked out go back with its cancellation (E5c).
        $this->stock->assertReversible($document);

        return $this->em->wrapInTransaction(function () use ($document, $by): BusinessDocument {
            $storno = (new BusinessDocument())
                ->setType(T::Cancellation)
                ->setCustomer($document->getCustomer())
                ->setProject($document->getProject())
                ->setCurrency($document->getCurrency())
                ->setBillingAddress($document->getBillingAddress())
                ->setShippingAddress($document->getShippingAddress())
                ->setSubject($document->getSubject())
                ->setCustomerReference($document->getCustomerReference())
                ->setServiceDate($document->getServiceDate() ?? $document->getDocumentDate())
                ->setServicePeriodStart($document->getServicePeriodStart());
            $storno->setWorkspace($document->getWorkspace());
            $storno->linkTo($document, $document);

            $position = 0;
            foreach ($document->getLines() as $line) {
                \assert($line instanceof BusinessDocumentLine);
                $copy = $this->converter->copyLine($line, $storno, $position++)->setSourceLine($line);
                if ($line->isItem()) {
                    $copy->setQuantity((string) BigDecimal::of($line->getQuantity())->negated());
                    // Same category and rate as the invoice (BusinessDocumentCalculator keeps them).
                    $copy->applyTax($line->getTaxCategory(), $line->getTaxRatePercent(), 0);
                }
                $storno->getLines()->add($copy);
            }
            $this->em->persist($storno);
            $this->em->flush();

            $this->poster->post($storno, $by);
            $document->markCancelled(new \DateTimeImmutable());
            $this->em->flush();
            $this->stock->reverse($document, $by);
            // The time is open again; the cancelled invoice's subscription
            // periods no longer count as billed (BillingPlanner).
            if ($document->getType() === T::Invoice) {
                $this->billedTime->release($document);
            }
            $this->receivables->documentChanged($document);
            $this->em->flush();

            return $storno;
        });
    }
}
