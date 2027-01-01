<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A custom field that already holds values keeps its `type` and `target`.
 *
 * @see CustomFieldSchemaStableValidator
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class CustomFieldSchemaStable extends Constraint
{
    public string $message = 'This field still holds {{ count }} value(s); its {{ field }} cannot change. Create a new field instead.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
