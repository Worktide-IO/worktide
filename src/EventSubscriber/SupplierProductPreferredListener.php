<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\SupplierProduct;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * One preferred supplier per article (E6a): marking one unmarks the others,
 * inside the flush transaction, and keeps loaded entities in step.
 */
#[AsEntityListener(event: Events::postPersist, entity: SupplierProduct::class)]
#[AsEntityListener(event: Events::postUpdate, entity: SupplierProduct::class)]
final class SupplierProductPreferredListener
{
    public function postPersist(SupplierProduct $entry, PostPersistEventArgs $args): void
    {
        $this->unmarkOthers($entry, $args->getObjectManager());
    }

    public function postUpdate(SupplierProduct $entry, PostUpdateEventArgs $args): void
    {
        $this->unmarkOthers($entry, $args->getObjectManager());
    }

    private function unmarkOthers(SupplierProduct $entry, \Doctrine\ORM\EntityManagerInterface $em): void
    {
        if (!$entry->isPreferred() || $entry->getProduct() === null) {
            return;
        }
        $em->getConnection()->executeStatement(
            'UPDATE supplier_products SET preferred = 0 WHERE product_id = ? AND id <> ? AND preferred = 1',
            [$entry->getProduct()->getId()->toBinary(), $entry->getId()->toBinary()],
        );
        $uow = $em->getUnitOfWork();
        foreach ($uow->getIdentityMap()[SupplierProduct::class] ?? [] as $other) {
            if ($other !== $entry && $other->getProduct() === $entry->getProduct() && $other->isPreferred()) {
                $other->setPreferred(false);
                $uow->setOriginalEntityProperty(spl_object_id($other), 'preferred', false);
            }
        }
    }
}
