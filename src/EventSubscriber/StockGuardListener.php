<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Product;
use App\Entity\Warehouse;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Keeps the stock journal the only truth (E5b), on every write path:
 *
 *  - a tracked article's stockQty changes only through StockLedger;
 *  - tracking is switched off, and a tracked article deleted, only when it
 *    is empty everywhere, or its journal would stop explaining the number
 *    shops see;
 *  - a warehouse is switched off only when it is empty and not the
 *    default, and the default mark moves by setting it on another one.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
final class StockGuardListener
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $entity = $event->getObject();
        if ($entity instanceof Product) {
            $this->product($event, $entity);
        } elseif ($entity instanceof Warehouse) {
            $this->warehouse($event, $entity);
        }
    }

    private function product(PreUpdateEventArgs $event, Product $product): void
    {
        $fromLedger = $product->consumeLedgerStockWrite();
        $wasTracked = $event->hasChangedField('stockTracked') ? (bool) $event->getOldValue('stockTracked') : $product->isStockTracked();

        if ($wasTracked && !$product->isStockTracked() && $this->nonZeroLevels($event, 'product', $product) > 0) {
            throw $this->conflict('"{article}" still has stock in a warehouse; book it out before you stop tracking it.', ['{article}' => $product->getName()]);
        }
        if ($event->hasChangedField('deletedAt') && $event->getOldValue('deletedAt') === null && $product->isStockTracked()
            && $this->nonZeroLevels($event, 'product', $product) > 0) {
            throw $this->conflict('"{article}" still has stock in a warehouse; book it out before you delete it.', ['{article}' => $product->getName()]);
        }
        // Switching tracking on in the same write may set the opening quantity.
        if ($wasTracked && $event->hasChangedField('stockQty') && !$fromLedger) {
            throw $this->conflict('The stock of "{article}" is kept in the stock journal; book a receipt or a correction instead.', ['{article}' => $product->getName()]);
        }
    }

    private function warehouse(PreUpdateEventArgs $event, Warehouse $warehouse): void
    {
        if ($event->hasChangedField('isDefault') && $event->getOldValue('isDefault') === true && !$warehouse->isDefault()) {
            throw $this->conflict('Make another warehouse the default instead.');
        }
        if ($event->hasChangedField('active') && $event->getOldValue('active') === true && !$warehouse->isActive()) {
            if ($warehouse->isDefault()) {
                throw $this->conflict('The default warehouse cannot be switched off; make another one the default first.');
            }
            if ($this->nonZeroLevels($event, 'warehouse', $warehouse) > 0) {
                throw $this->conflict('"{warehouse}" still holds stock; move it to another warehouse first.', ['{warehouse}' => $warehouse->getName()]);
            }
        }
    }

    /** @param array<string, string> $parameters */
    private function conflict(string $template, array $parameters = []): ConflictHttpException
    {
        return new ConflictHttpException($this->translator->trans($template, $parameters, 'validators'));
    }

    private function nonZeroLevels(PreUpdateEventArgs $event, string $field, object $entity): int
    {
        return (int) $event->getObjectManager()->createQuery(
            "SELECT COUNT(l.id) FROM App\\Entity\\StockLevel l WHERE l.{$field} = :e AND l.quantity <> 0"
        )->setParameter('e', $entity)->getSingleScalarResult();
    }
}
