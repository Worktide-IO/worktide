<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Fields that cannot change once the row exists (e.g. the attribute an option
 * belongs to). Compares with the values Doctrine loaded; new rows pass.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class FixedAfterCreate extends Constraint
{
    public string $message = 'This cannot be changed after creation.';

    /** @param list<string> $fields */
    public function __construct(public array $fields = [], mixed $options = null, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct($options, $groups, $payload);
    }

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
