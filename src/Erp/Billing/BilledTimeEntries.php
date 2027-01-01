<?php

declare(strict_types=1);

namespace App\Erp\Billing;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\TimeEntry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps the billed state of time entries in step with the invoice they are
 * on (erp-plan 2.8). Bulk DQL on purpose: these are bookkeeping consequences
 * of posting or cancelling, done under the poster's rights — the field rules
 * of TimeEntryBilledGuardListener (locked entries, own entries) are for
 * people editing entries, not for the invoice that bills them.
 */
final class BilledTimeEntries
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** Posting an invoice: its entries become billed (and frozen by the billed guard). */
    public function markBilled(BusinessDocument $invoice): int
    {
        return $this->update($invoice, 't.isBilled = true');
    }

    /** Cancelling an invoice: its entries are open again and can be billed anew. */
    public function release(BusinessDocument $invoice): int
    {
        return $this->update($invoice, 't.isBilled = false, t.invoiceLine = NULL');
    }

    /** Before deleting drafts: detach their entries without touching isBilled. */
    public function detach(BusinessDocument $draft): int
    {
        return $this->update($draft, 't.invoiceLine = NULL');
    }

    private function update(BusinessDocument $document, string $set): int
    {
        $count = (int) $this->em->createQuery(
            'UPDATE ' . TimeEntry::class . ' t SET ' . $set . ', t.version = t.version + 1 WHERE t.invoiceLine IN (SELECT l.id FROM ' . BusinessDocumentLine::class . ' l WHERE l.document = :doc)',
        )->setParameter('doc', $document)->execute();

        // Loaded entries would carry the old state into the next flush.
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[TimeEntry::class] ?? [] as $entry) {
            if ($entry instanceof TimeEntry && $entry->getInvoiceLine()?->getDocument() === $document) {
                $this->em->refresh($entry);
            }
        }

        return $count;
    }
}
