<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * No two hourly rates with the same dimensions and the same `validFrom` —
 * the resolver could not tell which one applies. Also: a rate for a person
 * needs that person to be a member of the workspace.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class UniqueHourlyRate extends Constraint
{
    public string $message = 'A rate for exactly these criteria and this start date already exists.';
    public string $memberMessage = 'This person is not a member of the workspace.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
