<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Code fixed after creation; input type changes only while the attribute has
 * no values (a change with values needs the conversion preview, E0d-2).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ProductAttributeSchemaStable extends Constraint
{
    public string $codeFixed = 'The code cannot be changed: ws_commerce and the sales channels map by it.';
    public string $typeHasValues = 'The input type cannot change while {{ count }} value(s) exist.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
