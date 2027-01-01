<?php

declare(strict_types=1);

namespace App\Erp\Dunning;

use App\Entity\BusinessDocument;
use App\Entity\DunningLevel;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which invoices are due for their next dunning level today (E4c).
 *
 * Level 1 is due `daysAfter` days after the invoice's due date; every later
 * level `daysAfter` days after the deadline of the latest notice. An
 * invoice paid in advance, settled, or already at the last active level is
 * never proposed; one with a draft notice is proposed with that draft, so
 * nobody drafts it twice.
 */
final class DunningPlanner
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DunningState $state,
    ) {}

    /** @return list<DunningProposal> most overdue first */
    public function proposals(Workspace $ws, \DateTimeImmutable $today): array
    {
        /** @var list<DunningLevel> $levels */
        $levels = $this->em->getRepository(DunningLevel::class)->findBy(['workspace' => $ws, 'active' => true], ['level' => 'ASC']);
        if ($levels === []) {
            return [];
        }

        /** @var list<BusinessDocument> $invoices */
        $invoices = $this->em->createQuery(
            'SELECT d, c FROM App\Entity\BusinessDocument d LEFT JOIN d.customer c
             WHERE d.workspace = :ws AND d.type = :invoice AND d.status = :posted
               AND d.openMinor > 0 AND d.prepaidAt IS NULL AND d.dueDate < :today
             ORDER BY d.dueDate ASC, d.number ASC'
        )->setParameters(['ws' => $ws, 'invoice' => T::Invoice, 'posted' => BusinessDocumentStatus::Posted, 'today' => $today->format('Y-m-d')])->getResult();
        if ($invoices === []) {
            return [];
        }

        $drafts = [];
        foreach ($this->em->createQuery(
            'SELECT n FROM App\Entity\BusinessDocument n WHERE n.workspace = :ws AND n.type = :type AND n.status = :draft AND n.source IN (:invoices)'
        )->setParameters(['ws' => $ws, 'type' => T::DunningNotice, 'draft' => BusinessDocumentStatus::Draft, 'invoices' => $invoices])->getResult() as $draft) {
            $drafts[$draft->getSource()->getId()->toRfc4122()] = $draft;
        }

        $out = [];
        foreach ($invoices as $invoice) {
            $next = null;
            foreach ($levels as $l) {
                if ($l->getLevel() > $invoice->getDunnedLevel()) {
                    $next = $l;
                    break;
                }
            }
            if ($next === null) {
                continue;
            }
            $from = $invoice->getDunnedLevel() === 0
                ? $invoice->getDueDate()
                : ($this->state->latestNotice($invoice)?->getDueDate() ?? $invoice->getDunnedOn() ?? $invoice->getDueDate());
            $dueOn = $from->modify('+' . $next->getDaysAfter() . ' days');
            if ($dueOn > $today) {
                continue;
            }
            $out[] = new DunningProposal(
                $invoice,
                $next,
                (int) $invoice->getDueDate()->diff($today)->days,
                $drafts[$invoice->getId()->toRfc4122()] ?? null,
            );
        }

        return $out;
    }
}
