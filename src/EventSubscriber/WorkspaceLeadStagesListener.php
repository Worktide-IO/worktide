<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Workspace;
use App\Service\Lead\LeadPipelineStageProvisioner;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * Every new workspace starts with the default acquisition pipeline, whichever
 * path created it (setup wizard, fixtures, imports, bootstrap commands).
 *
 * prePersist fires inside EntityManager::persist(), before any flush, so
 * persisting the stages here simply joins them to the same unit of work.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final class WorkspaceLeadStagesListener
{
    public function __construct(private readonly LeadPipelineStageProvisioner $provisioner) {}

    public function prePersist(PrePersistEventArgs $event): void
    {
        $workspace = $event->getObject();
        if ($workspace instanceof Workspace) {
            $this->provisioner->provisionDefaults($workspace);
        }
    }
}
