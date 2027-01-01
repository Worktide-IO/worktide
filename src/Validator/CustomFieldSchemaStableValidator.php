<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\CustomFieldDefinition;
use App\Repository\CustomFieldValueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Compares `type` and `target` with the values Doctrine loaded from the
 * database. Changing either while values exist would turn every stored value
 * into nonsense (a text under a number field, a project value on a task field)
 * without deleting a single row — data loss that no cascade rule catches.
 *
 * Validation gives the API a 422 with a violation on the field. The same rule
 * is enforced again in {@see \App\EventSubscriber\CustomFieldDefinitionGuardListener}
 * for write paths that skip validation.
 */
final class CustomFieldSchemaStableValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CustomFieldValueRepository $values,
    ) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CustomFieldSchemaStable) {
            throw new UnexpectedTypeException($constraint, CustomFieldSchemaStable::class);
        }
        if (!$value instanceof CustomFieldDefinition || $value->getId() === null) {
            return;
        }
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($value);
        if ($original === []) {
            return; // not managed yet → a new field, nothing stored against it
        }

        $changed = [];
        if (isset($original['type']) && $original['type'] !== $value->getType()) {
            $changed[] = 'type';
        }
        if (isset($original['target']) && $original['target'] !== $value->getTarget()) {
            $changed[] = 'target';
        }
        if ($changed === []) {
            return;
        }

        $count = $this->values->countForDefinition($value);
        if ($count === 0) {
            return;
        }
        foreach ($changed as $field) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ count }}', (string) $count)
                ->setParameter('{{ field }}', $field)
                ->atPath($field)
                ->addViolation();
        }
    }
}
