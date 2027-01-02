<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentStatus;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * GoBD: a posted document is final (erp-plan 2.3).
 *
 *  - Its fields never change again, except the way out: status
 *    posted → cancelled with its timestamp.
 *  - Its lines cannot be added, changed or removed.
 *  - It cannot be deleted; an invoice is corrected by cancelling it.
 *
 * Decided on the status the document had BEFORE this flush, so the flush
 * that posts a draft (and recalculates its lines) still goes through.
 * Works below the API as well: commands and services cannot bypass it.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::prePersist)]
final class PostedBusinessDocumentGuard
{
    /** Fields a posted document may still change (cancelling, bookkeeping columns). */
    private const array MUTABLE_AFTER_POSTING = ['status', 'cancelledAt', 'sentAt', 'openMinor', 'settledOn', 'dunnedLevel', 'dunnedOn', 'exportedAt', 'exportedCancellationAt', 'closedAt', 'updatedAt', 'updatedByUser'];

    /** Set once after posting (the archived PDF and e-invoice), never replaced. */
    private const array WRITE_ONCE_AFTER_POSTING = ['pdfPath', 'pdfChecksum', 'einvoicePath', 'einvoiceChecksum'];

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof BusinessDocument) {
            $before = self::status($args->hasChangedField('status') ? $args->getOldValue('status') : $entity->getStatus());
            if ($before === BusinessDocumentStatus::Draft) {
                return;
            }
            $illegal = array_diff(array_keys($args->getEntityChangeSet()), self::MUTABLE_AFTER_POSTING, self::WRITE_ONCE_AFTER_POSTING);
            foreach (self::WRITE_ONCE_AFTER_POSTING as $field) {
                if ($args->hasChangedField($field) && $args->getOldValue($field) !== null) {
                    $illegal[] = $field;
                }
            }
            if ($illegal !== []) {
                throw new ConflictHttpException(sprintf('Document %s is posted and cannot be changed (%s). Cancel it instead.', $entity->getNumber(), implode(', ', $illegal)));
            }
            if ($args->hasChangedField('status') && !($before === BusinessDocumentStatus::Posted && $entity->getStatus() === BusinessDocumentStatus::Cancelled)) {
                throw new ConflictHttpException('A posted document can only be cancelled.');
            }

            return;
        }
        if ($entity instanceof BusinessDocumentLine) {
            $this->assertDraft($args->getObjectManager(), $entity->getDocument());
        }
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof BusinessDocumentLine) {
            $this->assertDraft($args->getObjectManager(), $entity->getDocument());
        }
    }

    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        $document = match (true) {
            $entity instanceof BusinessDocument => $entity,
            $entity instanceof BusinessDocumentLine => $entity->getDocument(),
            default => null,
        };
        if ($document !== null) {
            $this->assertDraft($args->getObjectManager(), $document);
        }
    }

    private function assertDraft(\Doctrine\ORM\EntityManagerInterface $em, ?BusinessDocument $document): void
    {
        if ($document === null) {
            return;
        }
        $uow = $em->getUnitOfWork();
        if ($uow->isScheduledForInsert($document) || !$uow->isInIdentityMap($document)) {
            // Created in this flush: drafts or the lines of a document being built.
            if ($document->isDraft()) {
                return;
            }
        }
        $original = self::status($uow->getOriginalEntityData($document)['status'] ?? $document->getStatus());
        if ($original !== BusinessDocumentStatus::Draft) {
            throw new ConflictHttpException(sprintf('Document %s is posted and cannot be changed. Cancel it instead.', (string) $document->getNumber()));
        }
    }

    /** Original data may hold the raw column value instead of the enum. */
    private static function status(mixed $value): BusinessDocumentStatus
    {
        return $value instanceof BusinessDocumentStatus ? $value : BusinessDocumentStatus::from((string) $value);
    }
}
