<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Document;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Product;
use App\Entity\RolePermissionOverride;
use App\Entity\User;
use App\Entity\Workspace;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /v1/trash and POST /v1/trash/{type}/{id}/restore: soft-deleted records
 * become visible and restorable again — for holders of trash.restore only,
 * within their workspace, and never beyond what the entity voter lets them see.
 */
final class TrashTest extends WebTestCase
{
    use TenantFixtureTrait;

    private Workspace $ws;
    private User $admin;
    private User $member;

    protected function setUp(): void
    {
        $this->bootTenant();
        $this->ws = $this->makeWorkspace('trash');
        $this->admin = $this->makeUser('trash-admin-' . uniqid() . '@example.test');
        $this->member = $this->makeUser('trash-member-' . uniqid() . '@example.test');
        $this->makeMember($this->admin, $this->ws, WorkspaceMemberRole::Admin);
        $this->makeMember($this->member, $this->ws, WorkspaceMemberRole::Member);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testDeletedCustomerShowsUpWithWhoDeletedIt(): void
    {
        $customer = $this->makeCustomer($this->ws, 'Müller GmbH');
        $this->em->flush();
        $id = $customer->getId()->toRfc4122();

        $this->apiRequest('DELETE', '/v1/customers/' . $id, $this->jwt($this->admin));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());

        $this->trash($this->admin);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $item = $this->find('customer', $id);
        self::assertNotNull($item);
        self::assertSame('Müller GmbH', $item['label']);
        self::assertSame($this->admin->getId()->toRfc4122(), $item['deletedBy']['id'] ?? null);
        self::assertSame(1, $this->jsonBody()['counts']['customer']);
    }

    public function testRestoreBringsTheRecordBack(): void
    {
        $customer = $this->makeCustomer($this->ws, 'Zurück AG');
        $customer->softDelete();
        $this->em->flush();
        $id = $customer->getId()->toRfc4122();

        $this->apiGet('/v1/customers/' . $id, $this->jwt($this->admin));
        self::assertSame(404, $this->responseStatus());

        $this->restore($this->admin, 'customer', $id);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('Zurück AG', $this->jsonBody()['label']);

        $this->apiGet('/v1/customers/' . $id, $this->jwt($this->admin));
        self::assertSame(200, $this->responseStatus());

        $this->trash($this->admin);
        self::assertNull($this->find('customer', $id));
    }

    public function testMembersHaveNoTrashByDefault(): void
    {
        $customer = $this->makeCustomer($this->ws, 'Geheim');
        $customer->softDelete();
        $this->em->flush();

        $this->trash($this->member);
        self::assertSame(403, $this->responseStatus());

        $this->restore($this->member, 'customer', $customer->getId()->toRfc4122());
        self::assertSame(403, $this->responseStatus());
    }

    public function testWorkspaceMustBeNamed(): void
    {
        $this->apiRequest('GET', '/v1/trash', $this->jwt($this->admin));
        self::assertSame(400, $this->responseStatus());
    }

    public function testForeignTrashIsClosed(): void
    {
        $other = $this->makeWorkspace('trash-other');
        $foreignCustomer = $this->makeCustomer($other, 'Fremd');
        $foreignCustomer->softDelete();
        // A type without its own voter: only the workspace match stops it.
        $foreignProduct = (new Product())->setName('Fremdartikel')->setSku('F-' . uniqid())->setSlug('f-' . uniqid());
        $foreignProduct->setWorkspace($other);
        $foreignProduct->softDelete();
        $this->em->persist($foreignProduct);
        $this->em->flush();

        // Admin here, nobody there: the other workspace's trash stays shut.
        $this->trash($this->admin, $other);
        self::assertSame(403, $this->responseStatus());

        // Nor can a foreign record be restored through the own workspace.
        $this->restore($this->admin, 'customer', $foreignCustomer->getId()->toRfc4122());
        self::assertSame(404, $this->responseStatus());
        self::assertNotNull($this->em->getConnection()->fetchOne(
            'SELECT deleted_at FROM customers WHERE id = ?',
            [$foreignCustomer->getId()->toBinary()],
        ));

        $this->restore($this->admin, 'product', $foreignProduct->getId()->toRfc4122());
        self::assertSame(404, $this->responseStatus());
        self::assertNotNull($this->em->getConnection()->fetchOne(
            'SELECT deleted_at FROM products WHERE id = ?',
            [$foreignProduct->getId()->toBinary()],
        ));
    }

    public function testOnlyDeletedRecordsOfKnownTypesCanBeRestored(): void
    {
        $alive = $this->makeCustomer($this->ws, 'Lebt');
        $this->em->flush();

        $this->restore($this->admin, 'customer', $alive->getId()->toRfc4122());
        self::assertSame(404, $this->responseStatus());

        $this->restore($this->admin, 'user', $this->member->getId()->toRfc4122());
        self::assertSame(404, $this->responseStatus());

        $this->restore($this->admin, 'customer', 'not-a-uuid');
        self::assertSame(404, $this->responseStatus());
    }

    public function testGrantedMemberDoesNotSeeWhatTheVoterHides(): void
    {
        $override = (new RolePermissionOverride())
            ->setRole(WorkspaceMemberRole::Member)
            ->setCapability(Capability::TrashRestore)
            ->setIsGranted(true);
        $override->setWorkspace($this->ws);
        $this->em->persist($override);

        $private = (new Document())->setName('Gehaltsliste')->setIsPrivate(true);
        $private->setWorkspace($this->ws);
        $private->setCreatedByUser($this->admin);
        $private->softDelete();
        $this->em->persist($private);

        $product = (new Product())->setName('Schraube M4')->setSku('M4-' . uniqid())->setSlug('m4-' . uniqid());
        $product->setWorkspace($this->ws);
        $product->softDelete();
        $this->em->persist($product);
        $this->em->flush();

        $this->trash($this->member);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNotNull($this->find('product', $product->getId()->toRfc4122()));
        self::assertNull($this->find('document', $private->getId()->toRfc4122()));
        self::assertStringNotContainsString('Gehaltsliste', $this->rawBody());

        $this->restore($this->member, 'document', $private->getId()->toRfc4122());
        self::assertSame(404, $this->responseStatus());

        // The admin sees and restores it.
        $this->trash($this->admin);
        self::assertNotNull($this->find('document', $private->getId()->toRfc4122()));
    }

    public function testTypeFilter(): void
    {
        $customer = $this->makeCustomer($this->ws, 'Kunde');
        $customer->softDelete();
        $product = (new Product())->setName('Artikel')->setSku('A-' . uniqid())->setSlug('a-' . uniqid());
        $product->setWorkspace($this->ws);
        $product->softDelete();
        $this->em->persist($product);
        $this->em->flush();

        $this->trash($this->admin, null, '?type=product');
        self::assertSame(['product'], array_values(array_unique(array_column($this->jsonBody()['items'], 'type'))));

        $this->trash($this->admin, null, '?type=nonsense');
        self::assertSame(400, $this->responseStatus());
    }

    private function trash(User $user, ?Workspace $ws = null, string $query = ''): void
    {
        $this->apiRequest('GET', '/v1/trash' . $query, $this->jwt($user), [
            'HTTP_X_WORKSPACE_ID' => ($ws ?? $this->ws)->getId()->toRfc4122(),
        ]);
    }

    private function restore(User $user, string $type, string $id): void
    {
        $this->apiRequest('POST', sprintf('/v1/trash/%s/%s/restore', $type, $id), $this->jwt($user), [
            'HTTP_X_WORKSPACE_ID' => $this->ws->getId()->toRfc4122(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function find(string $type, string $id): ?array
    {
        foreach ($this->jsonBody()['items'] as $item) {
            if ($item['type'] === $type && $item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }
}
