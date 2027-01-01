<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class LocaleMapValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof LocaleMap) {
            throw new UnexpectedTypeException($constraint, LocaleMap::class);
        }
        if (!\is_array($value)) {
            return;
        }
        foreach ($value as $locale => $text) {
            if (!\is_string($locale) || !preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
                $this->context->buildViolation($constraint->invalidKey)->addViolation();

                return;
            }
            if (!\is_string($text) || mb_strlen($text) > $constraint->maxLength) {
                $this->context->buildViolation($constraint->invalidValue)->setParameter('{{ max }}', (string) $constraint->maxLength)->addViolation();

                return;
            }
        }
    }
}
