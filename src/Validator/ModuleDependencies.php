<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class-level constraint on {@see \App\Entity\WorkspaceModule}: enabling needs
 * the required modules on, disabling needs nothing on that requires it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ModuleDependencies extends Constraint
{
    public string $missingMessage = 'Module "{{ module }}" requires "{{ required }}" to be enabled first.';
    public string $inUseMessage = 'Module "{{ module }}" is required by "{{ dependent }}"; disable that first.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
