<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\SupplierProduct;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\WorkspaceModule;
use App\Erp\Purchasing\ReorderProposal;
use App\Tests\Support\TenantFixtureTrait;
use Brick\Math\BigDecimal;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E6c — reorder proposal and closing purchase orders: an article is
 * proposed when available + on order falls below its reorder point; the
 * quantity follows order quantity, supplier minimum and pack size; chosen
 * lines become one purchase order draft per supplier. A closed purchase
 * order no longer counts as on order.
 */
final class ReorderProposalTest extends WebTestCase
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

    public function testQuantityRules(): void
    {
        $sp = (new SupplierProduct())->setMinOrderQuantity('25')->setPackSize('10');
        self::assertSame('30.0000', (string) ReorderProposal::quantity(BigDecimal::of('5'), '20', $sp), 'order qty 20, at least 25, packs of 10');
        self::assertSame('40.0000', (string) ReorderProposal::quantity(BigDecimal::of('31'), '20', $sp), 'the gap wins over the order quantity');
        self::assertSame('3.0000', (string) ReorderProposal::quantity(BigDecimal::of('3'), null, null), 'without order quantity: fill the gap');
        self::assertSame('2.5000', (string) ReorderProposal::quantity(BigDecimal::of('2.5'), null, (new SupplierProduct())->setPackSize('0.5')));
    }

    public function testProposalCloseAndOrders(): void
    {
        $ctx = $this->seed();
        $owner = $ctx['owner'];
        $member = $ctx['member'];

        self::assertSame([
            ['Acme', [['Shirt', '30.0000', '5.0000', '0.0000']]],
            ['Beta', [['Cap', '3.0000', '2.0000', '0.0000']]],
            [null, [['Belt', '1.0000', '0.0000', '0.0000'], ['Tie', '1.0000', '0.0000', '0.0000']]],
        ], $this->proposal($member, $ctx));

        // Reserved lowers what is available; on order counts as coming.
        $sale = $this->createDocument($owner, $ctx, 'order', $ctx['plain']);
        $this->addLine($owner, $sale, $ctx['sock'], '45', '9');
        $this->action($owner, $sale, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $po = $this->createDocument($member, $ctx, 'purchase_order', $ctx['beta']);
        $this->addLine($member, $po, $ctx['cap'], '2', '1.5');
        $this->action($owner, $po, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([
            ['Acme', [['Shirt', '30.0000', '5.0000', '0.0000']]],
            ['Beta', [['Cap', '1.0000', '2.0000', '2.0000']]],
            [null, [['Belt', '1.0000', '0.0000', '0.0000'], ['Sock', '5.0000', '5.0000', '0.0000'], ['Tie', '1.0000', '0.0000', '0.0000']]],
        ], $this->proposal($member, $ctx));

        // The rest will not come: close it, and it is no longer on order.
        $this->action($member, $po, 'close');
        self::assertSame(403, $this->responseStatus());
        $this->action($owner, $po, 'close');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNotNull($this->jsonBody()['closedAt']);
        $this->action($owner, $po, 'close');
        self::assertSame(409, $this->responseStatus());
        self::assertSame('3.0000', $this->proposal($member, $ctx)[1][1][0][1]);
        $this->apiRequest('POST', $po . '/convert', $this->jwt($this->managed($member)), ['CONTENT_TYPE' => 'application/json'], '{"type":"goods_receipt"}');
        self::assertSame(409, $this->responseStatus());
        self::assertSame('Die Bestellung ist abgeschlossen; öffne sie wieder, um mehr zu empfangen.', $this->jsonBody()['detail']);
        $this->action($owner, $po, 'reopen');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNull($this->jsonBody()['closedAt']);
        self::assertSame('1.0000', $this->proposal($member, $ctx)[1][1][0][1]);
        $this->action($owner, $sale, 'close');
        self::assertSame(422, $this->responseStatus(), 'only purchase orders');

        // Chosen lines become drafts, one per supplier, at the supplier's price.
        $this->orders($member, $ctx, [['product' => $this->productIri($ctx['shirt']), 'quantity' => '30'], ['product' => $this->productIri($ctx['cap']), 'quantity' => '1,5']]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $orders = $this->jsonBody()['orders'];
        self::assertSame([['Acme', 1], ['Beta', 1]], array_map(static fn ($o) => [$o['supplierName'], $o['lineCount']], $orders));
        $this->em->clear();
        $acmeOrder = $this->em->find(BusinessDocument::class, $orders[0]['id']);
        self::assertTrue($acmeOrder->isDraft());
        $line = $acmeOrder->getLines()->first();
        self::assertSame(['Shirt', 'SHIRT', '30.0000', '4.2500', 'Ihre Art.-Nr. A-1', 'DE-7'], [$line->getName(), $line->getSku(), $line->getQuantity(), $line->getUnitPriceNet(), $line->getDescription(), $line->getTaxCode()?->getCode()]);
        self::assertSame(12750, $acmeOrder->getNetMinor());
        self::assertSame('1.5000', $this->em->find(BusinessDocument::class, $orders[1]['id'])->getLines()->first()->getQuantity());

        // Refusals.
        $this->orders($member, $ctx, [['product' => $this->productIri($ctx['belt']), 'quantity' => '1']]);
        self::assertSame(422, $this->responseStatus());
        self::assertSame('„Belt“ hat keinen Lieferanten: trage einen am Artikel ein.', $this->jsonBody()['detail']);
        $this->orders($member, $ctx, [['product' => $this->productIri($ctx['shirt']), 'quantity' => '0']]);
        self::assertSame('Gib für „Shirt“ eine Menge über null ein.', $this->jsonBody()['detail']);
        $this->orders($member, $ctx, [['product' => $this->productIri($ctx['shirt']), 'quantity' => '1'], ['product' => $this->productIri($ctx['shirt']), 'quantity' => '2']]);
        self::assertSame('Jeden Artikel nur einmal.', $this->jsonBody()['detail']);
        $this->orders($member, $ctx, []);
        self::assertSame('Wähle mindestens einen Artikel.', $this->jsonBody()['detail']);
        $other = $this->seed();
        $this->orders($member, $ctx, [['product' => $this->productIri($other['shirt']), 'quantity' => '1']]);
        self::assertSame('Wähle Artikel dieses Workspaces.', $this->jsonBody()['detail']);
        $this->apiGet('/v1/reorder_proposal?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['guest'])));
        self::assertSame(403, $this->responseStatus());
        $this->apiGet('/v1/reorder_proposal?workspace=' . $other['ws']->getId()->toRfc4122(), $this->jwt($this->managed($member)));
        self::assertSame(404, $this->responseStatus(), 'not a member there');
        $this->em->getConnection()->executeStatement('UPDATE workspace_modules SET enabled = 0 WHERE workspace_id = ? AND code = ?', [$ctx['ws']->getId()->toBinary(), WorkspaceModuleCode::Inventory->value]);
        $this->apiGet('/v1/reorder_proposal?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($member)));
        self::assertSame(404, $this->responseStatus(), 'no stock, no proposal');
    }

    /** @return list<array{0: ?string, 1: list<array{0: string, 1: string, 2: string, 3: string}>}> supplier → [name, quantity, available, on order] */
    private function proposal(User $user, array $ctx): array
    {
        $this->apiGet('/v1/reorder_proposal?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($user)));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return array_map(static fn ($g) => [$g['supplier']['name'] ?? null, array_map(static fn ($l) => [$l['name'], $l['quantity'], $l['available'], $l['onOrder']], $g['lines'])], $this->jsonBody()['groups']);
    }

    private function orders(User $user, array $ctx, array $lines): void
    {
        $this->apiRequest('POST', '/v1/reorder_proposal/orders', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode(['workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(), 'lines' => $lines], \JSON_THROW_ON_ERROR));
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('reo' . bin2hex(random_bytes(3)));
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
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::Inventory, WorkspaceModuleCode::Purchasing] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $this->em->flush();
        $p = (new CompanyProfile())->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')->setCountry('DE')->setTaxNumber('007/123/45678');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $acme = $this->makeCustomer($ws, 'Acme')->setIsVendor(true)->setCountry('DE');
        $beta = $this->makeCustomer($ws, 'Beta')->setIsVendor(true)->setCountry('DE');
        $plain = $this->makeCustomer($ws, 'Kunde GmbH')->setCountry('DE');
        $this->em->flush();
        $tax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $ws, 'code' => 'DE-19']);
        $make = function (string $name, string $stock, ?string $point, ?string $qty, bool $tracked = true) use ($ws, $tax): Product {
            $product = (new Product())->setName($name)->setSlug(strtolower($name) . '-' . uniqid())->setSku(strtoupper($name))->setStockQty($stock)->setStockTracked($tracked)->setTaxCode($tax);
            $product->setReorderPoint($point)->setReorderQuantity($qty);
            $product->setWorkspace($ws);
            $this->em->persist($product);

            return $product;
        };
        $shirt = $make('Shirt', '5', '10', '20');
        $cap = $make('Cap', '2', '5', null);
        $sock = $make('Sock', '50', '10', null);
        $belt = $make('Belt', '0', '1', null);
        $make('Scarf', '0', '10', null, false);
        $make('Glove', '0', null, null);
        $make('Hat', '10', '10', null); // exactly at the point: not below
        $make('Boot', '0', '10', null)->softDelete();
        $tie = $make('Tie', '0', '1', null); // two suppliers, none preferred: no choice made
        // The article's own tax code wins over the suggestion.
        $shirt->setTaxCode($this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $ws, 'code' => 'DE-7']));
        $this->em->flush();
        $link = function (Product $product, object $supplier, array $set): void {
            $sp = (new SupplierProduct())->setProduct($product)->setSupplier($supplier);
            foreach ($set as $k => $v) {
                $sp->{'set' . ucfirst($k)}($v);
            }
            $this->em->persist($sp);
        };
        $link($shirt, $acme, ['preferred' => true, 'supplierSku' => 'A-1', 'purchasePriceNet' => '4.25', 'minOrderQuantity' => '25', 'packSize' => '10']);
        $link($shirt, $beta, ['purchasePriceNet' => '3.90']);
        $link($cap, $beta, ['purchasePriceNet' => '1.50']);
        $link($tie, $acme, []);
        $link($tie, $beta, []);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'guest' => $guest, 'acme' => $acme, 'beta' => $beta, 'plain' => $plain, 'shirt' => $shirt, 'cap' => $cap, 'sock' => $sock, 'belt' => $belt];
    }

    private function createDocument(User $user, array $ctx, string $type, object $partner): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . $partner->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        return $this->jsonBody()['@id'];
    }

    private function addLine(User $user, string $docIri, Product $product, string $qty, string $price): void
    {
        $tax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($product)->getWorkspace(), 'code' => 'DE-19']);
        $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'document' => $docIri, 'product' => $this->productIri($product), 'name' => $product->getName(), 'quantity' => $qty, 'unitPriceNet' => $price,
            'taxCode' => '/v1/tax_codes/' . $tax->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    private function action(User $user, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function productIri(Product $p): string
    {
        return '/v1/products/' . $p->getId()->toRfc4122();
    }

    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
