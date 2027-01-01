<?php

declare(strict_types=1);

namespace App\Validator;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class FixedAfterCreateValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof FixedAfterCreate) {
            throw new UnexpectedTypeException($constraint, FixedAfterCreate::class);
        }
        if (!\is_object($value)) {
            return;
        }
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($value);
        if ($original === []) {
            return; // new row
        }
        $accessor = PropertyAccess::createPropertyAccessor();
        foreach ($constraint->fields as $field) {
            if (\array_key_exists($field, $original) && $original[$field] !== $accessor->getValue($value, $field)) {
                $this->context->buildViolation($constraint->message)->atPath($field)->addViolation();
            }
        }
    }
}
