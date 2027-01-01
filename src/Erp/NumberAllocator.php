<?php

declare(strict_types=1);

namespace App\Erp;

use App\Entity\Enum\BusinessDocumentType;
use App\Entity\NumberRange;
use App\Entity\Workspace;
use App\Repository\NumberRangeRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hands out document numbers — the only code path that may.
 *
 * Must run inside the transaction that also persists the document: the range
 * row is locked (SELECT … FOR UPDATE) until that transaction commits, so two
 * concurrent postings queue instead of getting the same number, and a rolled
 * back posting does not burn a number. Calling it outside a transaction is a
 * programming error and throws.
 */
final class NumberAllocator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberRangeRepository $ranges,
    ) {}

    public function allocate(Workspace $workspace, BusinessDocumentType $type, \DateTimeImmutable $documentDate): string
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('Document numbers must be allocated inside the transaction that stores the document.');
        }

        $range = $this->ranges->findOneBy(['workspace' => $workspace, 'documentType' => $type]);
        if (!$range instanceof NumberRange) {
            throw new \DomainException(\sprintf('No number range for "%s" in this workspace; enable the module first.', $type->value));
        }
        // refresh() re-reads the row WITH the lock: the identity map may hold
        // a stale counter from earlier in the request.
        $this->em->refresh($range, LockMode::PESSIMISTIC_WRITE);

        $number = $range->take($documentDate);
        $this->em->flush();

        return $number;
    }
}
