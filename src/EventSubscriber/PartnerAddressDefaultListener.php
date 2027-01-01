<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\PartnerAddress;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps "at most one preferred address per partner and type", and makes the
 * first address of a type preferred so a partner with addresses always has
 * a default. Runs on every write path, in the same flush.
 *
 * When a preferred address is deleted, no other one is promoted on its own:
 * which address becomes the default is a decision, not a guess. Documents
 * then fall back to the partner's main address.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class PartnerAddressDefaultListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(PartnerAddress::class);

        $touched = array_filter(
            [...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()],
            static fn (object $e): bool => $e instanceof PartnerAddress && $e->getCustomer() !== null,
        );

        foreach ($touched as $address) {
            /** @var PartnerAddress $address */
            $siblings = array_filter(
                $em->getRepository(PartnerAddress::class)->findBy([
                    'customer' => $address->getCustomer(),
                    'type' => $address->getType(),
                ]),
                static fn (PartnerAddress $other): bool => $other !== $address && !$uow->isScheduledForDelete($other),
            );

            if (!$address->isPreferred()) {
                if ($uow->isScheduledForInsert($address) && !array_filter($siblings, static fn (PartnerAddress $o) => $o->isPreferred())) {
                    $address->setPreferred(true);
                    $uow->recomputeSingleEntityChangeSet($meta, $address);
                }
                continue;
            }

            foreach ($siblings as $other) {
                if ($other->isPreferred()) {
                    $other->setPreferred(false);
                    // A sibling not otherwise changed in this flush needs a fresh
                    // change set; recompute only works for already scheduled ones.
                    if ($uow->isScheduledForUpdate($other) || $uow->isScheduledForInsert($other)) {
                        $uow->recomputeSingleEntityChangeSet($meta, $other);
                    } else {
                        $uow->computeChangeSet($meta, $other);
                    }
                }
            }
        }
    }
}
