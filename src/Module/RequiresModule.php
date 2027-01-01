<?php

declare(strict_types=1);

namespace App\Module;

use App\Entity\Enum\WorkspaceModuleCode;

/**
 * Marks an ERP entity as belonging to one or more modules. While none of them
 * is on in a workspace, {@see \App\ApiPlatform\Doctrine\ModuleScopeExtension}
 * hides its rows (collections empty, items 404); write operations add
 * `is_granted('module:<code>', object.getWorkspace())` to their security.
 * Several modules mean "any of" — number ranges serve sales and purchasing.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RequiresModule
{
    /** @var list<WorkspaceModuleCode> */
    public readonly array $modules;

    public function __construct(WorkspaceModuleCode ...$modules)
    {
        if ($modules === []) {
            throw new \InvalidArgumentException('RequiresModule needs at least one module.');
        }
        $this->modules = array_values($modules);
    }
}
