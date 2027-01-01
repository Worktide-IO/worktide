<?php

declare(strict_types=1);

namespace App\Validator;

use App\Catalog\ProductValueStore;
use App\Entity\ProductAttribute;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ProductAttributeSchemaStableValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductValueStore $values,
    ) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ProductAttributeSchemaStable) {
            throw new UnexpectedTypeException($constraint, ProductAttributeSchemaStable::class);
        }
        if (!$value instanceof ProductAttribute) {
            return;
        }
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($value);
        if ($original === []) {
            return;
        }
        if (($original['code'] ?? null) !== $value->getCode()) {
            $this->context->buildViolation($constraint->codeFixed)->atPath('code')->addViolation();
        }
        if (($original['inputType'] ?? null) !== $value->getInputType()) {
            $count = $this->values->countForAttribute($value);
            if ($count > 0) {
                $this->context->buildViolation($constraint->typeHasValues)
                    ->setParameter('{{ count }}', (string) $count)
                    ->atPath('inputType')
                    ->addViolation();
            }
        }
    }
}
