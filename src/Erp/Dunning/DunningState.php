<?php

declare(strict_types=1);

namespace App\Erp\Dunning;

use App\Entity\BusinessDocument;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a dunning notice demands and where an invoice stands in the
 * procedure (E4c).
 *
 * The notice's snapshot is computed when it is drafted and again when it is
 * posted — a payment in between lowers what it demands — and is frozen from
 * then on. The invoice's level is recomputed from its posted notices after
 * every post and cancel, never counted up, so a cancelled notice lowers it
 * again.
 */
final class DunningState
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * @param array{level: int, levelName: string} $level
     *
     * @throws DocumentRuleException
     */
    public function refreshSnapshot(BusinessDocument $notice, array $level): void
    {
        $invoice = $notice->getSource();
        if ($notice->getType() !== T::DunningNotice || $invoice === null || $invoice->getType() !== T::Invoice) {
            throw new DocumentRuleException('A dunning notice belongs to an invoice.');
        }
        $open = (int) $invoice->getOpenMinor();
        if ($invoice->getStatus() !== BusinessDocumentStatus::Posted || $open <= 0) {
            throw new DocumentRuleException('Invoice {{ number }} is paid: there is nothing to dun.', ['{{ number }}' => (string) $invoice->getNumber()], conflict: true);
        }
        // The notice is still a draft here, so every posted notice is an earlier one.
        $earlierFees = 0;
        foreach ($this->postedNotices($invoice) as $earlier) {
            $earlierFees += max(0, (int) $earlier->getOpenMinor());
        }
        $fee = $notice->getGrossMinor();

        $notice->setDunningSnapshot([
            'level' => $level['level'],
            'levelName' => $level['levelName'],
            'invoice' => [
                'number' => $invoice->getNumber(),
                'documentDate' => $invoice->getDocumentDate()->format('Y-m-d'),
                'dueDate' => $invoice->getDueDate()?->format('Y-m-d'),
                'grossMinor' => $invoice->getGrossMinor(),
                'paidMinor' => $invoice->getGrossMinor() - $open,
                'openMinor' => $open,
            ],
            'earlierFeesMinor' => $earlierFees,
            'feeMinor' => $fee,
            'totalMinor' => $open + $earlierFees + $fee,
            'deadline' => $notice->getDueDate()?->format('Y-m-d'),
        ]);
    }

    /** After a notice is posted or cancelled. */
    public function recompute(BusinessDocument $invoice): void
    {
        $level = 0;
        $on = null;
        foreach ($this->postedNotices($invoice) as $n) {
            $level = max($level, (int) ($n->getDunningSnapshot()['level'] ?? 0));
            $on = $on === null || $n->getDocumentDate() > $on ? $n->getDocumentDate() : $on;
        }
        $invoice->markDunned($level, $on);
    }

    /** The latest posted notice — its deadline starts the clock for the next level. */
    public function latestNotice(BusinessDocument $invoice): ?BusinessDocument
    {
        $notices = $this->postedNotices($invoice);

        return $notices === [] ? null : end($notices);
    }

    /** @return list<BusinessDocument> oldest first */
    public function postedNotices(BusinessDocument $invoice): array
    {
        return $this->em->createQuery(
            'SELECT n FROM App\Entity\BusinessDocument n WHERE n.source = :invoice AND n.type = :type AND n.status = :posted ORDER BY n.documentDate ASC, n.number ASC'
        )->setParameters(['invoice' => $invoice, 'type' => T::DunningNotice, 'posted' => BusinessDocumentStatus::Posted])->getResult();
    }
}
