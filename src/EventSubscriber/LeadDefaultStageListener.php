<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Lead;
use App\Service\Lead\LeadPipelineStageProvisioner;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * A new lead without a stage lands in its workspace's default stage. The stage
 * is not writable over the API, so this is the only way a lead gets its first
 * stage — for API POSTs, list imports and the research agent alike.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final class LeadDefaultStageListener
{
    public function __construct(private readonly LeadPipelineStageProvisioner $provisioner) {}

    public function prePersist(PrePersistEventArgs $event): void
    {
        $lead = $event->getObject();
        if ($lead instanceof Lead && $lead->getStage() === null) {
            $lead->setStage($this->provisioner->defaultStageFor($lead->getWorkspace()));
        }
    }
}
