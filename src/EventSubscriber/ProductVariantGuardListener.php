<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Product;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Variants live off their parent's values and price (E5a). Moving the parent
 * to the trash while variants are live would leave them selling with half
 * their data, so it is refused until the variants are deleted first. Covers
 * every write path that soft-deletes through the entity.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
final class ProductVariantGuardListener
{
    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $product = $event->getObject();
        if (!$product instanceof Product || !$event->hasChangedField('deletedAt') || $event->getOldValue('deletedAt') !== null) {
            return;
        }
        $live = (int) $event->getObjectManager()->createQuery(
            'SELECT COUNT(p.id) FROM App\Entity\Product p WHERE p.variantParent = :parent AND p.deletedAt IS NULL'
        )->setParameter('parent', $product)->getSingleScalarResult();
        if ($live > 0) {
            throw new ConflictHttpException(sprintf('"%s" still has %d variants; delete them first.', $product->getName(), $live));
        }
    }
}
