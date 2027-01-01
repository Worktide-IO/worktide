<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps the stored totals of draft documents in step with their lines: on
 * every flush that touches a draft document or one of its lines, the lines
 * get their tax category/rate from their tax code and their net amount, and
 * the document its net/tax/gross and tax breakdown (TotalsCalculator,
 * EN 16931 rounding).
 *
 * Posted documents are never recalculated — their figures are what was
 * posted (and PostedBusinessDocumentGuard refuses any change anyway).
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class BusinessDocumentTotalsListener
{
    public function __construct(private readonly BusinessDocumentCalculator $calculator) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        /** @var array<int, BusinessDocument> $documents */
        $documents = [];
        /** @var array<int, array<int, BusinessDocumentLine>> $added */
        $added = [];
        /** @var array<int, true> $removed spl ids of lines being deleted */
        $removed = [];

        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if ($entity instanceof BusinessDocument) {
                $documents[spl_object_id($entity)] = $entity;
            } elseif ($entity instanceof BusinessDocumentLine && $entity->getDocument() !== null) {
                $doc = $entity->getDocument();
                $documents[spl_object_id($doc)] = $doc;
                $added[spl_object_id($doc)][spl_object_id($entity)] = $entity;
            }
        }
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof BusinessDocumentLine && $entity->getDocument() !== null) {
                $doc = $entity->getDocument();
                $documents[spl_object_id($doc)] = $doc;
                $removed[spl_object_id($entity)] = true;
            }
        }

        $docMeta = $em->getClassMetadata(BusinessDocument::class);
        $lineMeta = $em->getClassMetadata(BusinessDocumentLine::class);

        foreach ($documents as $docId => $document) {
            if (!$document->isDraft() || $uow->isScheduledForDelete($document)) {
                continue;
            }

            $lines = [];
            foreach ($document->getLines() as $line) {
                $lines[spl_object_id($line)] = $line;
            }
            foreach ($added[$docId] ?? [] as $id => $line) {
                $lines[$id] = $line;
            }
            $lines = array_filter($lines, static fn (int $id) => !isset($removed[$id]), \ARRAY_FILTER_USE_KEY);

            foreach ($this->calculator->recalculate($document, $lines) as $line) {
                $this->recompute($uow, $lineMeta, $line);
            }
            $this->recompute($uow, $docMeta, $document);
        }
    }

    private function recompute(\Doctrine\ORM\UnitOfWork $uow, \Doctrine\ORM\Mapping\ClassMetadata $meta, object $entity): void
    {
        if ($uow->isScheduledForInsert($entity)) {
            // Insert change sets are computed from the entity at execution time.
            $uow->recomputeSingleEntityChangeSet($meta, $entity);

            return;
        }
        if ($uow->isInIdentityMap($entity)) {
            $uow->recomputeSingleEntityChangeSet($meta, $entity);
        }
    }
}
