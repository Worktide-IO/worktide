<?php

declare(strict_types=1);

namespace App\Erp\Payments;

use App\Entity\BusinessDocument;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\PaymentAllocation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps BusinessDocument::openMinor and settledOn (erp-plan 2.6, E4).
 *
 * A receivable is a posted invoice, or a posted credit note that corrects no
 * invoice (the customer's credit). A credit note that corrects an invoice is
 * not a receivable of its own: it lowers what is open on that invoice.
 *
 *   invoice      open = gross − credit notes correcting it − allocations
 *                (an invoice paid in advance is settled from the start)
 *   credit note  open = −gross − allocations (allocations are negative)
 *   dunning notice with a fee  open = fee − allocations
 *
 * Recomputed from scratch each time instead of adding deltas, so a missed
 * event never leaves a wrong balance behind.
 */
final class ReceivableLedger
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function recompute(BusinessDocument $doc): void
    {
        if ($doc->getStatus() !== BusinessDocumentStatus::Posted || !\in_array($doc->getType(), [T::Invoice, T::CreditNote, T::DunningNotice], true)) {
            $doc->settle(null, null);

            return;
        }
        // A reminder without fee owes nothing of its own; the invoice carries the debt.
        if ($doc->getType() === T::DunningNotice && $doc->getGrossMinor() === 0) {
            $doc->settle(null, null);

            return;
        }
        if ($doc->getType() === T::CreditNote && $doc->getCorrects() !== null) {
            $doc->settle(0, $doc->getDocumentDate());

            return;
        }
        if ($doc->getPrepaidAt() !== null) {
            $doc->settle(0, $doc->getPrepaidAt());

            return;
        }

        $open = $doc->getType() === T::CreditNote ? -$doc->getGrossMinor() : $doc->getGrossMinor();
        // The day of the last payment or credit — not the document date: a
        // payment booked after the fact may well lie before it.
        $last = null;

        if ($doc->getType() === T::Invoice) {
            $credits = $this->em->createQuery(
                'SELECT COALESCE(SUM(c.grossMinor), 0) AS total, MAX(c.documentDate) AS last FROM ' . BusinessDocument::class . ' c
                 WHERE c.corrects = :doc AND c.type = :credit AND c.status = :posted',
            )->setParameters(['doc' => $doc, 'credit' => T::CreditNote, 'posted' => BusinessDocumentStatus::Posted])->getSingleResult();
            $open -= (int) $credits['total'];
            $last = self::later($last, $credits['last']);
        }

        $paid = $this->em->createQuery(
            'SELECT COALESCE(SUM(a.amountMinor), 0) AS total, MAX(p.receivedOn) AS last FROM ' . PaymentAllocation::class . ' a JOIN a.payment p
             WHERE a.document = :doc',
        )->setParameter('doc', $doc)->getSingleResult();
        $open -= (int) $paid['total'];
        $last = self::later($last, $paid['last']);

        $doc->settle($open, $open === 0 ? ($last ?? $doc->getDocumentDate()) : null);
    }

    /** After posting or cancelling: the document itself and the invoice it corrects. */
    public function documentChanged(BusinessDocument $doc): void
    {
        $this->recompute($doc);
        if ($doc->getType() === T::CreditNote && $doc->getCorrects() !== null) {
            $this->recompute($doc->getCorrects());
        }
    }

    private static function later(?\DateTimeImmutable $a, mixed $b): ?\DateTimeImmutable
    {
        if ($b === null) {
            return $a;
        }
        $b = $b instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($b) : new \DateTimeImmutable((string) $b);

        return $a === null || $b > $a ? $b : $a;
    }
}
