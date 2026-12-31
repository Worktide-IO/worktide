<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module;

use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\RolePermissionOverride;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Module\ModuleRegistry;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E0a — per-workspace module switches: who may toggle, the dependency
 * rules, tenant boundaries and the registry the ERP code asks.
 */
final class WorkspaceModuleTest extends WebTestCase
{
    use TenantFixtureTrait;

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testOwnerEnablesModuleAndIsStamped(): void
    {
        $ctx = $this->seed();
        $this->enable($ctx['owner'], $ctx['ws'], 'sales');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $body = $this->jsonBody();
        self::assertSame('sales', $body['code']);
        self::assertTrue($body['enabled']);
        self::assertNotEmpty($body['enabledAt']);
        self::assertSame('/v1/users/' . $ctx['owner']->getId()?->toRfc4122(), $body['enabledBy']);
    }

    public function testAdminMayToggleByDefault(): void
    {
        $ctx = $this->seed();
        $this->enable($ctx['admin'], $ctx['ws'], 'inventory');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    public function testMemberMayNotToggle(): void
    {
        $ctx = $this->seed();
        $this->enable($ctx['member'], $ctx['ws'], 'sales');
        self::assertSame(403, $this->responseStatus());
        self::assertNull($this->row($ctx['ws'], WorkspaceModuleCode::Sales));
    }

    public function testRevokedManageSettingsBlocksAdmin(): void
    {
        $ctx = $this->seed();
        $override = (new RolePermissionOverride())->setRole(WorkspaceMemberRole::Admin)
            ->setCapability(Capability::WorkspaceManageSettings)->setIsGranted(false);
        $override->setWorkspace($ctx['ws']);
        $this->em->persist($override);
        $this->em->flush();

        $this->enable($ctx['admin'], $ctx['ws'], 'sales');
        self::assertSame(403, $this->responseStatus());
    }

    public function testMemberCanReadModules(): void
    {
        $ctx = $this->seed();
        $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $this->apiGet('/v1/workspace_modules?workspace=/v1/workspaces/' . $ctx['ws']->getId()?->toRfc4122(), $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        self::assertSame(['sales'], array_column($this->jsonBody()['member'], 'code'));
    }

    public function testEnablingRequiresDependencies(): void
    {
        $ctx = $this->seed();
        $this->enable($ctx['owner'], $ctx['ws'], 'einvoice');
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('sales', $this->rawBody());

        $this->enable($ctx['owner'], $ctx['ws'], 'sales');
        $this->enable($ctx['owner'], $ctx['ws'], 'einvoice');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    public function testCommerceNeedsBothSalesAndInventory(): void
    {
        $ctx = $this->seed();
        $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $this->enable($ctx['owner'], $ctx['ws'], 'commerce');
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('inventory', $this->rawBody());
    }

    public function testDisablingIsBlockedWhileDependentsAreOn(): void
    {
        $ctx = $this->seed();
        $sales = $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $einvoice = $this->persistModule($ctx['ws'], WorkspaceModuleCode::EInvoice);

        $this->toggle($ctx['owner'], $sales, false);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('einvoice', $this->rawBody());

        $this->toggle($ctx['owner'], $einvoice, false);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->toggle($ctx['owner'], $sales, false);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertFalse($this->jsonBody()['enabled']);
    }

    public function testReEnablingRestampsActor(): void
    {
        $ctx = $this->seed();
        $sales = $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales, enabled: false);

        $this->toggle($ctx['admin'], $sales, true);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('/v1/users/' . $ctx['admin']->getId()?->toRfc4122(), $this->jsonBody()['enabledBy']);
    }

    public function testSecondRowForSameModuleIsRejected(): void
    {
        $ctx = $this->seed();
        $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $this->enable($ctx['owner'], $ctx['ws'], 'sales');
        self::assertSame(422, $this->responseStatus());
    }

    public function testUnknownModuleIsRejected(): void
    {
        $ctx = $this->seed();
        $this->enable($ctx['owner'], $ctx['ws'], 'payroll');
        self::assertContains($this->responseStatus(), [400, 422]);
    }

    public function testOutsiderCannotToggleForeignWorkspace(): void
    {
        $ctx = $this->seed();
        $outsider = $this->makeUser('outsider-' . uniqid() . '@example.test');
        $this->makeMember($outsider, $this->makeWorkspace('own'), WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->enable($outsider, $ctx['ws'], 'sales');
        self::assertContains($this->responseStatus(), [400, 403], $this->rawBody());
        self::assertNull($this->row($ctx['ws'], WorkspaceModuleCode::Sales));

        $sales = $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $this->toggle($outsider, $sales, false);
        self::assertContains($this->responseStatus(), [403, 404]);

        $this->apiGet('/v1/workspace_modules', $this->jwt($outsider));
        self::assertSame([], $this->jsonBody()['member']);
    }

    public function testCodeCannotBeChangedByPatch(): void
    {
        $ctx = $this->seed();
        $sales = $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $this->apiPatch('/v1/workspace_modules/' . $sales->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['code' => 'inventory']);
        $this->em->clear();
        self::assertNotNull($this->row($ctx['ws'], WorkspaceModuleCode::Sales));
        self::assertNull($this->row($ctx['ws'], WorkspaceModuleCode::Inventory));
    }

    public function testRegistryFollowsToggles(): void
    {
        $ctx = $this->seed();
        /** @var ModuleRegistry $registry */
        $registry = static::getContainer()->get(ModuleRegistry::class);

        self::assertFalse($registry->isEnabled($ctx['ws'], WorkspaceModuleCode::Sales));
        $sales = $this->persistModule($ctx['ws'], WorkspaceModuleCode::Sales);
        self::assertTrue($registry->isEnabled($ctx['ws'], WorkspaceModuleCode::Sales), 'a flush must drop the cached answer');

        $sales->setEnabled(false);
        $this->em->flush();
        self::assertFalse($registry->isEnabled($ctx['ws'], WorkspaceModuleCode::Sales));

        $other = $this->makeWorkspace('other');
        $this->em->flush();
        $this->persistModule($other, WorkspaceModuleCode::Inventory);
        self::assertSame([], $registry->enabledCodes($ctx['ws']), 'another workspace\'s modules never show up');
    }

    // --- helpers ------------------------------------------------------------

    /** @return array{ws: Workspace, owner: User, admin: User, member: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('erp');
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'admin' => $admin, 'member' => $member];
    }

    private function persistModule(Workspace $ws, WorkspaceModuleCode $code, bool $enabled = true): WorkspaceModule
    {
        $module = (new WorkspaceModule())->setCode($code)->setEnabled($enabled);
        $module->setWorkspace($ws);
        $this->em->persist($module);
        $this->em->flush();

        return $module;
    }

    private function row(Workspace $ws, WorkspaceModuleCode $code): ?WorkspaceModule
    {
        return $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $ws->getId(), 'code' => $code]);
    }

    private function enable(User $user, Workspace $ws, string $code): void
    {
        $this->apiRequest('POST', '/v1/workspace_modules', $this->jwt($user), [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode([
            'workspace' => '/v1/workspaces/' . $ws->getId()?->toRfc4122(),
            'code' => $code,
            'enabled' => true,
        ], \JSON_THROW_ON_ERROR));
    }

    private function toggle(User $user, WorkspaceModule $module, bool $enabled): void
    {
        $this->apiPatch('/v1/workspace_modules/' . $module->getId()?->toRfc4122(), $this->jwt($user), ['enabled' => $enabled]);
    }
}
