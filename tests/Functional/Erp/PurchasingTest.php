<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Enum\PartnerAddressType;
use App\Entity\PartnerAddress;
use App\Entity\PaymentTerm;
use App\Entity\Warehouse;
use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E6b — purchase orders and goods receipts: drafted with
 * purchasing.create, posted and cancelled with purchasing.approve; a posted
 * order is "on order", a posted receipt books stock in, cancelling takes out
 * what it brought. A workspace can buy without the sales module.
 */
final class PurchasingTest extends WebTestCase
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

    public function testOrderReceiveCancel(): void
    {
        $ctx = $this->seed();
        $owner = $ctx['owner'];
        $member = $ctx['member'];

        // Only suppliers; a buyer drafts, the approver posts.
        self::assertSame('', $this->createDocument($member, $ctx, 'purchase_order', ['customer' => $this->partnerIri($ctx['plain'])]));
        self::assertSame(422, $this->responseStatus(), substr($this->rawBody(), 0, 300));
        self::assertSame('Markiere den Partner zuerst als Lieferanten.', $this->jsonBody()['violations'][0]['message']);
        $po = $this->createDocument($member, $ctx, 'purchase_order');
        self::assertNotSame('', $po, $this->rawBody());
        self::assertSame('/v1/payment_terms/' . $ctx['term']->getId()->toRfc4122(), $this->jsonBody()['paymentTerm'], "the supplier's terms");
        self::assertNull($this->jsonBody()['shippingAddress'], 'delivered to us');
        $this->addLine($member, $po, ['product' => $this->productIri($ctx['shirt']), 'name' => 'Shirt', 'quantity' => '10', 'unitPriceNet' => '4.25', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($member, $po, 'post');
        self::assertSame(403, $this->responseStatus(), 'buyers do not order on their own');
        $this->action($owner, $po, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('BE-' . date('Y') . '-00001', $this->jsonBody()['number']);
        self::assertSame(['2.0000', '10.0000'], $this->stock($ctx));
        self::assertSame([], $this->movements($po), 'an order moves nothing');
        $draft = $this->createDocument($member, $ctx, 'purchase_order');
        $this->addLine($member, $draft, ['product' => $this->productIri($ctx['shirt']), 'name' => 'Shirt', 'quantity' => '7', 'unitPriceNet' => '4', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        self::assertSame(['2.0000', '10.0000'], $this->stock($ctx), 'a draft is not on order');

        // No sales here; a receipt comes from an order.
        self::assertSame('', $this->createDocument($member, $ctx, 'quote', ['customer' => $this->partnerIri($ctx['plain'])]));
        self::assertSame(403, $this->responseStatus());
        self::assertSame('', $this->createDocument($member, $ctx, 'goods_receipt'));
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Einen Wareneingang legst du aus einer Bestellung an.', $this->jsonBody()['violations'][0]['message']);

        // Partial receipt: 6 of 10.
        $gr1 = $this->convert($member, $po, 'goods_receipt');
        self::assertNotSame('', $gr1, $this->rawBody());
        $this->patchShirtLine($member, $gr1, '6');
        $this->action($member, $gr1, 'post');
        self::assertSame(403, $this->responseStatus());
        $this->action($owner, $gr1, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('WE-' . date('Y') . '-00001', $this->jsonBody()['number']);
        self::assertSame([['receipt', '6.0000', '8.0000']], $this->movements($gr1));
        self::assertSame(['8.0000', '4.0000'], $this->stock($ctx));

        $this->action($owner, $po, 'cancel');
        self::assertSame(409, $this->responseStatus(), 'receipts first');

        // The rest; cancelling it takes it out again.
        $gr2 = $this->convert($member, $po, 'goods_receipt');
        self::assertSame('4.0000', $this->reload($gr2)->getLines()->first()->getQuantity());
        $this->action($owner, $gr2, 'post');
        self::assertSame(['12.0000', '0.0000'], $this->stock($ctx));
        $this->action($member, $gr2, 'cancel');
        self::assertSame(403, $this->responseStatus());
        // Another default meanwhile: the goods still leave where they came in.
        $conn = $this->em->getConnection();
        $conn->executeStatement('UPDATE warehouses SET is_default = 0 WHERE workspace_id = ?', [$ctx['ws']->getId()->toBinary()]);
        $conn->executeStatement('UPDATE warehouses SET is_default = 1 WHERE id = ?', [$ctx['outer']->getId()->toBinary()]);
        $this->action($owner, $gr2, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['receipt', '4.0000', '12.0000'], ['receipt', '-4.0000', '8.0000']], $this->movements($gr2));
        self::assertSame(['8.0000', '4.0000'], $this->stock($ctx));

        // Goods that left already cannot be taken out by a cancellation.
        $this->apiRequest('POST', '/v1/stock_movements', $this->jwt($this->managed($owner)), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(), 'product' => $this->productIri($ctx['shirt']),
            'reason' => 'adjustment', 'quantity' => '-5', 'note' => 'Bruch',
            'warehouse' => '/v1/warehouses/' . $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => 'MAIN'])->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->action($owner, $gr1, 'cancel');
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Von „Shirt“ sind im Lager „Hauptlager“ nur 3 vorrätig.', $this->jsonBody()['detail']);

        // A receipt posted while stock was not kept gives nothing back.
        $gr3 = $this->convert($member, $po, 'goods_receipt');
        self::assertNotSame('', $gr3, $this->rawBody());
        $this->toggle($ctx, WorkspaceModuleCode::Inventory, false);
        $this->action($owner, $gr3, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->toggle($ctx, WorkspaceModuleCode::Inventory, true);
        $this->action($owner, $gr3, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($gr3));
        self::assertSame('3.0000', $this->stock($ctx)[0]);

        // Purchasing documents follow the purchasing module, not sales.
        $this->apiGet('/v1/business_documents?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($member)));
        self::assertSame(5, $this->jsonBody()['totalItems']);
        $this->toggle($ctx, WorkspaceModuleCode::Sales, true);
        $this->toggle($ctx, WorkspaceModuleCode::Purchasing, false);
        $this->apiGet('/v1/business_documents?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($member)));
        self::assertSame(0, $this->jsonBody()['totalItems']);
        $this->apiGet($po, $this->jwt($this->managed($member)));
        self::assertSame(404, $this->responseStatus());
        $this->apiGet('/v1/business_document_lines?document=' . basename($po), $this->jwt($this->managed($member)));
        self::assertSame(0, $this->jsonBody()['totalItems']);
        $this->action($owner, $gr1, 'cancel');
        self::assertSame(404, $this->responseStatus());
    }

    private function toggle(array $ctx, WorkspaceModuleCode $code, bool $on): void
    {
        $conn = $this->em->getConnection();
        $ws = $ctx['ws']->getId()->toBinary();
        if ($conn->fetchOne('SELECT 1 FROM workspace_modules WHERE workspace_id = ? AND code = ?', [$ws, $code->value]) === false) {
            $conn->executeStatement('INSERT INTO workspace_modules (id, workspace_id, code, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())', [\Symfony\Component\Uid\Uuid::v7()->toBinary(), $ws, $code->value, (int) $on]);
        } else {
            $conn->executeStatement('UPDATE workspace_modules SET enabled = ? WHERE workspace_id = ? AND code = ?', [(int) $on, $ws, $code->value]);
        }
        $this->em->clear();
    }

    /** @return array{0: string, 1: string} total, on order */
    private function stock(array $ctx): array
    {
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&product=' . $ctx['shirt']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $row = $this->jsonBody()['member'][0];

        return [$row['total'], $row['onOrder']];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function movements(string $docIri): array
    {
        $this->em->clear();
        $doc = $this->em->find(BusinessDocument::class, basename($docIri));
        $rows = $this->em->getRepository(StockMovement::class)->findBy(['document' => $doc], ['createdAt' => 'ASC']);
        usort($rows, static fn (StockMovement $a, StockMovement $b) => [$a->getCreatedAt(), -(float) $a->getLevelAfter()] <=> [$b->getCreatedAt(), -(float) $b->getLevelAfter()]);

        return array_map(static fn (StockMovement $m) => [$m->getReason()->value, $m->getQuantity(), $m->getLevelAfter()], $rows);
    }

    private function patchShirtLine(User $user, string $docIri, string $qty): void
    {
        $line = $this->reload($docIri)->getLines()->first();
        $this->apiPatch('/v1/business_document_lines/' . $line->getId()->toRfc4122(), $this->jwt($this->managed($user)), ['quantity' => $qty]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('pur' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        foreach ([$owner, $member] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Purchasing, WorkspaceModuleCode::Inventory] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $this->em->flush();
        $p = (new CompanyProfile())
            ->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $term = (new PaymentTerm())->setCode('L30')->setName('30 Tage netto')->setNetDays(30);
        $term->setWorkspace($ws);
        $this->em->persist($term);
        $this->em->flush();
        $supplier = $this->makeCustomer($ws, 'Textil Großhandel')->setIsVendor(true)->setSupplierPaymentTerm($term)
            ->setCountry('DE')->setAddressLine1('Lagerweg 2')->setZip('20095')->setCity('Hamburg');
        $plain = $this->makeCustomer($ws, 'Kunde GmbH');
        // Its own warehouse address: purchase orders are delivered to us, not there.
        $ship = (new PartnerAddress())->setType(PartnerAddressType::Shipping)->setAddressLine1('Rampe 9')->setZip('20095')->setCity('Hamburg')->setCountry('DE');
        $ship->setCustomer($supplier);
        $this->em->persist($ship);
        $outer = (new Warehouse())->setName('Außenlager')->setCode('OUT');
        $outer->setWorkspace($ws);
        $this->em->persist($outer);
        $shirt = (new Product())->setName('Shirt')->setSlug('shirt-' . uniqid())->setSku('SHIRT')->setStockQty('2')->setStockTracked(true);
        $shirt->setWorkspace($ws);
        $this->em->persist($shirt);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'supplier' => $supplier, 'plain' => $plain, 'shirt' => $shirt, 'term' => $term, 'outer' => $outer];
    }

    /** @param array<string, mixed> $extra */
    private function createDocument(User $user, array $ctx, string $type, array $extra = []): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(array_merge([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => $this->partnerIri($ctx['supplier']),
        ], $extra), \JSON_THROW_ON_ERROR));

        return $this->responseStatus() === 201 ? $this->jsonBody()['@id'] : '';
    }

    /** @param array<string, mixed> $line */
    private function addLine(User $user, string $docIri, array $line): void
    {
        $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['document' => $docIri] + $line, \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    private function action(User $user, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function convert(User $user, string $docIri, string $type): string
    {
        $this->apiRequest('POST', $docIri . '/convert', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode(['type' => $type], \JSON_THROW_ON_ERROR));

        return $this->responseStatus() === 201 ? $this->jsonBody()['@id'] : '';
    }

    private function reload(string $iri): BusinessDocument
    {
        $this->em->clear();

        return $this->em->find(BusinessDocument::class, basename($iri));
    }

    private function partnerIri(object $c): string
    {
        return '/v1/customers/' . $c->getId()->toRfc4122();
    }

    private function productIri(Product $p): string
    {
        return '/v1/products/' . $p->getId()->toRfc4122();
    }

    private function taxIri(array $ctx, string $code): string
    {
        return '/v1/tax_codes/' . $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => $code])->getId()->toRfc4122();
    }

    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
