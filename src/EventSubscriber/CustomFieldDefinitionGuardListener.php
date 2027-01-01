<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\CustomFieldDefinition;
use App\Repository\CustomFieldValueRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Keeps user data alive when someone edits the custom-field *schema*.
 *
 * The values table references its definition with ON DELETE CASCADE, so
 * removing a definition used to wipe every value of that field in every
 * project, task and time entry — silently and irreversibly. Archiving
 * (`isArchived`) hides a field from forms but keeps its values, so that is
 * the way to retire a field that is in use:
 *
 *  1. A definition with stored values cannot be removed (409, with the count
 *     and the hint to archive instead). An unused definition can.
 *  2. While values exist, `type` and `target` are fixed. A text value is not a
 *     number and a project value is not a task value; changing either would
 *     leave every stored value meaningless without deleting a row. The API
 *     reports this as a 422 through {@see \App\Validator\CustomFieldSchemaStable};
 *     the check here is the backstop for writes that skip validation.
 *
 * A Doctrine listener rather than a check in the API processor, so every
 * write path is covered: generic API, batch endpoint, services, commands.
 * It applies to system writes too — there is no trusted actor for whom
 * losing data unasked is fine. Workspace deletion is unaffected: it cascades
 * in the database, below the ORM, and removes values and definitions together.
 *
 * ConflictHttpException thrown from em->remove()/flush() inside the API
 * processor is rendered by API Platform as a 409 problem response.
 */
#[AsDoctrineListener(event: Events::preRemove)]
#[AsDoctrineListener(event: Events::preUpdate)]
final class CustomFieldDefinitionGuardListener
{
    public function __construct(private readonly CustomFieldValueRepository $values) {}

    public function preRemove(PreRemoveEventArgs $event): void
    {
        $definition = $event->getObject();
        if (!$definition instanceof CustomFieldDefinition) {
            return;
        }
        $count = $this->values->countForDefinition($definition);
        if ($count > 0) {
            throw new ConflictHttpException(sprintf(
                'The field "%s" still holds %d value(s). Archive it instead (isArchived = true) to keep them.',
                $definition->getLabel(),
                $count,
            ));
        }
    }

    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $definition = $event->getObject();
        if (!$definition instanceof CustomFieldDefinition) {
            return;
        }
        $locked = array_values(array_filter(
            ['type', 'target'],
            static fn (string $field): bool => $event->hasChangedField($field),
        ));
        if ($locked === []) {
            return;
        }
        $count = $this->values->countForDefinition($definition);
        if ($count > 0) {
            throw new ConflictHttpException(sprintf(
                'The field "%s" still holds %d value(s); its %s cannot change. Create a new field instead.',
                $definition->getLabel(),
                $count,
                implode(' and ', $locked),
            ));
        }
    }
}
