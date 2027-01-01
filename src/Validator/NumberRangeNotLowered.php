<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** nextNumber of an existing range may only go up — a lower value would hand out numbers twice. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class NumberRangeNotLowered extends Constraint
{
    public string $message = 'The next number cannot be lowered (from {{ old }} to {{ new }}); numbers would be issued twice.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
