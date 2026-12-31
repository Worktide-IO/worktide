<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\NumberRange;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class NumberRangeNotLoweredValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NumberRangeNotLowered) {
            throw new UnexpectedTypeException($constraint, NumberRangeNotLowered::class);
        }
        if (!$value instanceof NumberRange || $value->getId() === null || !$this->em->contains($value)) {
            return;
        }

        $original = $this->em->getUnitOfWork()->getOriginalEntityData($value);
        $old = $original['nextNumber'] ?? null;
        if (\is_int($old) && $value->getNextNumber() < $old) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ old }}', (string) $old)
                ->setParameter('{{ new }}', (string) $value->getNextNumber())
                ->atPath('nextNumber')
                ->addViolation();
        }
    }
}
