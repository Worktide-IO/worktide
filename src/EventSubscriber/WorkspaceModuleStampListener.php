<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Entity\WorkspaceModule;
use App\Module\ModuleRegistry;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Stamps who switched a module on and when, and drops the registry's cached
 * answer for that workspace so later checks in the same request see the new
 * state. onFlush (not preUpdate) because enabledAt/enabledBy are not part of
 * the change set a PATCH of `enabled` produces.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class WorkspaceModuleStampListener
{
    public function __construct(
        private readonly Security $security,
        private readonly ModuleRegistry $registry,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(WorkspaceModule::class);
        $user = $this->security->getUser();
        $actor = $user instanceof User ? $user : null;
        $now = new \DateTimeImmutable();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof WorkspaceModule) {
                if ($entity->isEnabled()) {
                    $entity->stampEnabled($actor, $now);
                    $uow->recomputeSingleEntityChangeSet($meta, $entity);
                }
                $this->registry->forget($entity->getWorkspace());
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof WorkspaceModule) {
                continue;
            }
            $change = $uow->getEntityChangeSet($entity)['enabled'] ?? null;
            if ($change !== null && $change[0] === false && $change[1] === true) {
                $entity->stampEnabled($actor, $now);
                $uow->recomputeSingleEntityChangeSet($meta, $entity);
            }
            $this->registry->forget($entity->getWorkspace());
        }
    }
}
