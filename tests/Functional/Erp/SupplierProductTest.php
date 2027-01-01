<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\SupplierProduct;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E6a — supplier articles and the reorder point on the article.
 */
final class SupplierProductTest extends WebTestCase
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

    public function testSupplierArticles(): void
    {
        $ctx = $this->seed();
        $member = $this->jwt($this->managed($ctx['member']));
        $owner = $this->jwt($this->managed($ctx['owner']));
        $guest = $this->jwt($this->managed($ctx['guest']));
        $shirt = '/v1/products/' . $ctx['shirt']->getId()->toRfc4122();
        $acme = '/v1/customers/' . $ctx['acme']->getId()->toRfc4122();
        $beta = '/v1/customers/' . $ctx['beta']->getId()->toRfc4122();
        $plain = '/v1/customers/' . $ctx['plain']->getId()->toRfc4122();

        $this->post($guest, ['product' => $shirt, 'supplier' => $acme]);
        self::assertSame(403, $this->responseStatus(), 'guests do not buy');
        $this->post($member, ['product' => $shirt, 'supplier' => $plain]);
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Markiere den Partner zuerst als Lieferanten.', $this->violation('supplier'));
        $this->post($member, ['product' => $shirt, 'supplier' => $acme, 'packSize' => '0', 'purchasePriceNet' => '-1']);
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Gib mehr als null ein, höchstens vier Nachkommastellen.', $this->violation('packSize'));
        self::assertSame('Gib null oder mehr ein, höchstens vier Nachkommastellen.', $this->violation('purchasePriceNet'));

        $this->post($member, ['product' => $shirt, 'supplier' => $acme, 'supplierSku' => ' A-100 ', 'purchasePriceNet' => '4,25', 'currency' => 'eur', 'minOrderQuantity' => '10', 'packSize' => '5', 'leadTimeDays' => 3, 'preferred' => true]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $first = $this->jsonBody();
        self::assertSame(['A-100', '4.2500', 'EUR', '10.0000', '5.0000', 3, true], [$first['supplierSku'], $first['purchasePriceNet'], $first['currency'], $first['minOrderQuantity'], $first['packSize'], $first['leadTimeDays'], $first['preferred']]);
        $this->post($member, ['product' => $shirt, 'supplier' => $acme]);
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Dieser Lieferant ist für den Artikel schon eingetragen.', $this->violation('supplier'));

        // The second preferred one takes over.
        $this->post($member, ['product' => $shirt, 'supplier' => $beta, 'purchasePriceNet' => '3.90', 'preferred' => true]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $second = $this->jsonBody();
        $this->apiGet('/v1/supplier_products?product=' . $ctx['shirt']->getId()->toRfc4122(), $member);
        self::assertSame([[$second['id'], true], [$first['id'], false]], array_map(static fn ($r) => [$r['id'], $r['preferred']], $this->jsonBody()['member']), 'preferred first');
        // And back by PATCH.
        $this->apiPatch('/v1/supplier_products/' . $first['id'], $member, ['preferred' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        self::assertFalse($this->em->find(SupplierProduct::class, $second['id'])->isPreferred());

        // A non-preferred entry leaves the preferred one alone.
        $this->post($member, ['product' => $shirt, 'supplier' => '/v1/customers/' . $ctx['gamma']->getId()->toRfc4122(), 'preferred' => false]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        self::assertTrue($this->em->find(SupplierProduct::class, $first['id'])->isPreferred());

        // Without its articles a partner can stop being a supplier.
        $this->apiRequest('DELETE', '/v1/supplier_products/' . $second['id'], $member);
        self::assertSame(204, $this->responseStatus());
        $this->apiPatch($beta, $owner, ['isVendor' => false]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        // Reorder point and quantity live on the article.
        $this->apiPatch($shirt, $owner, ['reorderPoint' => '-1']);
        self::assertSame(422, $this->responseStatus());
        $this->apiPatch($shirt, $owner, ['reorderPoint' => '20', 'reorderQuantity' => '0']);
        self::assertSame(422, $this->responseStatus());
        $this->apiPatch($shirt, $owner, ['reorderPoint' => '20', 'reorderQuantity' => '50']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['20.0000', '50.0000'], [$this->jsonBody()['reorderPoint'], $this->jsonBody()['reorderQuantity']]);

        // With them it stays one (last: the refused flush closes the shared entity manager).
        $this->apiPatch($acme, $owner, ['isVendor' => false]);
        self::assertSame(409, $this->responseStatus());
        self::assertSame('Dieser Partner liefert 1 Artikel: entferne ihn dort zuerst als Lieferanten.', $this->jsonBody()['detail']);
    }

    public function testRulesOutsideTheApi(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $shirt = $this->managed($ctx['shirt']);
        $a = (new SupplierProduct())->setProduct($shirt)->setSupplier($this->managed($ctx['acme']))->setPreferred(true);
        $b = (new SupplierProduct())->setProduct($shirt)->setSupplier($this->managed($ctx['beta']));
        $this->em->persist($a);
        $this->em->persist($b);
        $this->em->flush();

        // Loaded entities follow the database: marking b unmarks a in memory too.
        $b->setPreferred(true);
        $this->em->flush();
        self::assertFalse($a->isPreferred());

        // A supplier of another workspace.
        $foreign = (new SupplierProduct())->setProduct($shirt)->setSupplier($this->managed($other['acme']));
        $paths = array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array(static::getContainer()->get('validator')->validate($foreign)));
        self::assertContains('supplier', $paths);
    }

    public function testModuleOff(): void
    {
        $ctx = $this->seed();
        $member = $this->jwt($this->managed($ctx['member']));
        $shirt = '/v1/products/' . $ctx['shirt']->getId()->toRfc4122();
        $beta = '/v1/customers/' . $ctx['beta']->getId()->toRfc4122();
        // Module off: no supplier articles.
        $this->em->getConnection()->executeStatement('UPDATE workspace_modules SET enabled = 0 WHERE workspace_id = ? AND code = ?', [$ctx['ws']->getId()->toBinary(), WorkspaceModuleCode::Purchasing->value]);
        $this->post($member, ['product' => $shirt, 'supplier' => $beta]);
        self::assertContains($this->responseStatus(), [403, 404]);
    }

    private function violation(string $path): ?string
    {
        foreach ($this->jsonBody()['violations'] ?? [] as $v) {
            if ($v['propertyPath'] === $path) {
                return $v['message'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $body */
    private function post(string $token, array $body): void
    {
        $this->apiRequest('POST', '/v1/supplier_products', $token, ['CONTENT_TYPE' => 'application/ld+json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('sup' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $guest = $this->makeUser('guest-' . uniqid() . '@example.test');
        foreach ([$owner, $member, $guest] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->makeMember($guest, $ws, WorkspaceMemberRole::Guest);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Inventory, WorkspaceModuleCode::Purchasing] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $acme = $this->makeCustomer($ws, 'Acme Textil')->setIsVendor(true);
        $beta = $this->makeCustomer($ws, 'Beta Handel')->setIsVendor(true);
        $gamma = $this->makeCustomer($ws, 'Gamma GmbH')->setIsVendor(true);
        $plain = $this->makeCustomer($ws, 'Kunde GmbH');
        $shirt = (new Product())->setName('Shirt')->setSlug('shirt-' . uniqid())->setSku('SHIRT');
        $shirt->setWorkspace($ws);
        $this->em->persist($shirt);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'guest' => $guest, 'acme' => $acme, 'beta' => $beta, 'plain' => $plain, 'gamma' => $gamma, 'shirt' => $shirt];
    }

    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
