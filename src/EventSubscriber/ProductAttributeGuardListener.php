<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Catalog\ProductValueStore;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\ProductAttributeSet;
use Doctrine\DBAL\ParameterType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Keeps product values alive when someone edits the attribute schema
 * (erp-plan 2.7, same approach as the custom-field guard).
 *
 *  1. An attribute with values cannot be removed (409 with the count and the
 *     hint to archive it). An unused one can.
 *  2. A used option cannot be removed: merge it into another option or
 *     archive it.
 *  3. An attribute set that articles use cannot be removed.
 *  4. Code and input type stay fixed while values exist. The API reports
 *     this as 422 through {@see \App\Validator\ProductAttributeSchemaStable};
 *     this is the backstop for writes that skip validation.
 *
 * A Doctrine listener, so every write path is covered. The RESTRICT foreign
 * keys on the value tables are the second line below it, for raw SQL.
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::preUpdate)]
final class ProductAttributeGuardListener
{
    public function __construct(private readonly ProductValueStore $values) {}

    public function preRemove(PreRemoveEventArgs $event): void
    {
        $object = $event->getObject();
        if ($object instanceof ProductAttribute) {
            $count = $this->values->countForAttribute($object);
            if ($count > 0) {
                throw new ConflictHttpException(sprintf(
                    'The attribute "%s" still holds %d value(s). Archive it instead (isArchived = true) to keep them.',
                    $object->getName(),
                    $count,
                ));
            }
        } elseif ($object instanceof ProductAttributeSet) {
            // Soft-deleted articles count too: they come back from the trash with their set.
            $count = (int) $event->getObjectManager()->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM products WHERE attribute_set_id = :s',
                ['s' => $object->getId()->toBinary()],
                ['s' => ParameterType::BINARY],
            );
            if ($count > 0) {
                throw new ConflictHttpException(sprintf(
                    'The attribute set "%s" is used by %d article(s). Assign them another set first.',
                    $object->getName(),
                    $count,
                ));
            }
        } elseif ($object instanceof ProductAttributeOption) {
            $count = $this->values->countForOption($object);
            if ($count > 0) {
                throw new ConflictHttpException(sprintf(
                    'The option "%s" is used by %d product(s). Merge it into another option or archive it.',
                    $object->getName(),
                    $count,
                ));
            }
        }
    }

    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $attribute = $event->getObject();
        if (!$attribute instanceof ProductAttribute) {
            return;
        }
        $locked = array_values(array_filter(
            ['code', 'inputType'],
            static fn (string $field): bool => $event->hasChangedField($field),
        ));
        if ($locked === []) {
            return;
        }
        // The code is fixed regardless of values: the channels map by it.
        if (\in_array('code', $locked, true) || $this->values->countForAttribute($attribute) > 0) {
            throw new ConflictHttpException(sprintf(
                'The %s of attribute "%s" cannot change.',
                implode(' and ', $locked),
                $attribute->getName(),
            ));
        }
    }
}
