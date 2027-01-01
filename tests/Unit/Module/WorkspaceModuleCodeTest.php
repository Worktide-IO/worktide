<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module;

use App\Entity\Enum\WorkspaceModuleCode;
use PHPUnit\Framework\TestCase;

final class WorkspaceModuleCodeTest extends TestCase
{
    public function testGraphHasNoCycles(): void
    {
        foreach (WorkspaceModuleCode::cases() as $module) {
            self::assertNotContains($module, $module->requiresTransitively(), "{$module->value} must not depend on itself");
        }
    }

    public function testRequiredByMirrorsRequires(): void
    {
        foreach (WorkspaceModuleCode::cases() as $module) {
            foreach ($module->requires() as $required) {
                self::assertContains($module, $required->requiredBy());
            }
        }
    }

    public function testCommerceNeedsSalesAndInventory(): void
    {
        self::assertEqualsCanonicalizing(
            [WorkspaceModuleCode::Sales, WorkspaceModuleCode::Inventory],
            WorkspaceModuleCode::Commerce->requiresTransitively(),
        );
        self::assertSame([], WorkspaceModuleCode::Sales->requires());
    }
}
