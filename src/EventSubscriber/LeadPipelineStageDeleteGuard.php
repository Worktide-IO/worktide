<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Lead;
use App\Entity\LeadPipelineStage;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * leads.stage_id is ON DELETE RESTRICT, so deleting a stage that still holds
 * leads would surface as a 500 from the FK. Refuse it up front with a 409 the
 * settings UI can explain ("move the leads first"). Workspace deletion is not
 * affected: it cascades in the database without loading stages.
 */
#[AsDoctrineListener(event: Events::preRemove)]
final class LeadPipelineStageDeleteGuard
{
    public function preRemove(PreRemoveEventArgs $event): void
    {
        $stage = $event->getObject();
        if (!$stage instanceof LeadPipelineStage) {
            return;
        }

        $inUse = (int) $event->getObjectManager()->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(Lead::class, 'l')
            ->where('l.stage = :stage')
            ->setParameter('stage', $stage->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();

        if ($inUse > 0) {
            throw new ConflictHttpException(\sprintf('The stage still holds %d lead(s); move them to another stage first.', $inUse));
        }
    }
}
