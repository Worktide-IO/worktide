<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PaymentTerm;
use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E5c — stock and sales documents: posted orders reserve, delivery
 * notes and invoices book out (the same goods once, whichever comes first),
 * cancelling books back, and nothing goes below zero.
 */
final class DocumentStockTest extends WebTestCase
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

    public function testOrderDeliveryInvoiceAndCancellations(): void
    {
        $ctx = $this->seed();
        $shirt = $ctx['shirt'];
        $admin = $ctx['admin'];

        // A posted order reserves; its service line does not touch stock.
        $order = $this->createDocument($admin, $ctx, 'order');
        $this->addLine($admin, $order, ['product' => $this->productIri($shirt), 'name' => 'Shirt', 'quantity' => '4', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->addLine($admin, $order, ['product' => $this->productIri($ctx['service']), 'name' => 'Montage', 'quantity' => '1', 'unitPriceNet' => '50', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($admin, $order, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['10.0000', '4.0000', '6.0000'], $this->stock($ctx));
        self::assertSame([], $this->movements($order), 'an order moves nothing');

        // Partial delivery: 3 of 4 leave, 1 stays reserved.
        $delivery = $this->convert($admin, $order, 'delivery_note');
        self::assertNotSame('', $delivery, $this->rawBody());
        $this->patchShirtLine($admin, $delivery, $shirt, '3');
        $this->action($admin, $delivery, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['delivery', '-3.0000', '7.0000']], $this->movements($delivery));
        self::assertSame(['7.0000', '1.0000', '6.0000'], $this->stock($ctx));

        // The order invoiced in full: only the undelivered one leaves now.
        $invoice = $this->convert($admin, $order, 'invoice');
        $this->action($admin, $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['delivery', '-1.0000', '6.0000']], $this->movements($invoice));
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));

        // Cancelling the invoice brings back what it moved, and the reservation.
        $this->action($admin, $invoice, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['delivery', '-1.0000', '6.0000'], ['delivery', '1.0000', '7.0000']], $this->movements($invoice));
        self::assertSame(['7.0000', '1.0000', '6.0000'], $this->stock($ctx));

        // Invoice first, delivery note after: still once.
        $invoice2 = $this->convert($admin, $order, 'invoice');
        $this->action($admin, $invoice2, 'post');
        self::assertSame([['delivery', '-1.0000', '6.0000']], $this->movements($invoice2));
        $delivery2 = $this->convert($admin, $order, 'delivery_note');
        self::assertNotSame('', $delivery2, $this->rawBody());
        $this->action($admin, $delivery2, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($delivery2), 'the invoice already moved the fourth shirt');
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));

        // Cancelling the first delivery note: the invoice still says four left.
        $this->action($admin, $delivery, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));
        $this->action($admin, $invoice2, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['9.0000', '3.0000', '6.0000'], $this->stock($ctx), 'only delivery note 2 (1 shirt) is left');
    }

    public function testDirectDocumentsWarehouseAndShortage(): void
    {
        $ctx = $this->seed();
        $admin = $ctx['admin'];
        $shirt = $ctx['shirt'];

        // A direct invoice for goods books out; not more than there is.
        $invoice = $this->createDocument($admin, $ctx, 'invoice');
        $this->addLine($admin, $invoice, ['product' => $this->productIri($shirt), 'name' => 'Shirt', 'quantity' => '12', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($admin, $invoice, 'post');
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Von „Shirt“ sind im Lager „Hauptlager“ nur 10 vorrätig.', $this->jsonBody()['detail']);
        self::assertTrue($this->reload($invoice)->isDraft(), 'nothing posted');
        $this->patchShirtLine($admin, $invoice, $shirt, '2');
        $this->action($admin, $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['8.0000', '0.0000', '8.0000'], $this->stock($ctx));

        // The document's warehouse decides where from.
        $ext = (new Warehouse())->setName('Außenlager')->setCode('EXT');
        $ext->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($ext);
        $this->em->flush();
        $delivery = $this->createDocument($admin, $ctx, 'delivery_note', ['warehouse' => '/v1/warehouses/' . $ext->getId()->toRfc4122()]);
        self::assertNotSame('', $delivery, $this->rawBody());
        $this->addLine($admin, $delivery, ['product' => $this->productIri($shirt), 'name' => 'Shirt', 'quantity' => '1', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($admin, $delivery, 'post');
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('„Außenlager“ nur 0', $this->jsonBody()['detail']);

        // A switched-off warehouse cannot take goods back: the cancellation waits.
        $this->action($admin, $invoice, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['10.0000', '0.0000', '10.0000'], $this->stock($ctx));

        // Module off: documents post and cancel without touching stock.
        $this->switchInventory($ctx, false);
        $this->apiPatch($delivery, $this->jwt($this->managed($admin)), ['warehouse' => null]);
        $this->action($admin, $delivery, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($delivery));
        self::assertSame('10.0000', $this->em->find(Product::class, $shirt->getId())->getStockQty());

        $order = $this->createDocument($admin, $ctx, 'order');
        $this->addLine($admin, $order, ['product' => $this->productIri($shirt), 'name' => 'Shirt', 'quantity' => '2', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($admin, $order, 'post');
        $fromOrder = $this->convert($admin, $order, 'delivery_note');
        $this->action($admin, $fromOrder, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        // A document that booked nothing when posted gives nothing back when cancelled.
        $this->switchInventory($ctx, true);
        $this->action($admin, $delivery, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($delivery));
        $this->action($admin, $fromOrder, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($fromOrder), 'its goods never left the journal');
        self::assertSame(['10.0000', '2.0000', '8.0000'], $this->stock($ctx), 'the order is still open');
    }

    public function testCancelledBookerLeavesTheGoodsWithTheOtherDocument(): void
    {
        $ctx = $this->seed();
        $admin = $ctx['admin'];
        $order = $this->createDocument($admin, $ctx, 'order');
        $this->addLine($admin, $order, ['product' => $this->productIri($ctx['shirt']), 'name' => 'Shirt', 'quantity' => '4', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        // A draft order reserves nothing.
        self::assertSame(['10.0000', '0.0000', '10.0000'], $this->stock($ctx));
        $this->action($admin, $order, 'post');

        $invoice = $this->convert($admin, $order, 'invoice');
        $this->action($admin, $invoice, 'post');
        $delivery = $this->convert($admin, $order, 'delivery_note');
        $this->action($admin, $delivery, 'post');
        self::assertSame([], $this->movements($delivery), 'the invoice booked the goods out');
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));

        // The invoice goes, the delivery note still says the goods left.
        $this->action($admin, $invoice, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));
        // Now the delivery note goes too: the goods the invoice booked out come back.
        $this->action($admin, $delivery, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['delivery', '4.0000', '10.0000']], $this->movements($delivery));
        self::assertSame(['10.0000', '4.0000', '6.0000'], $this->stock($ctx));

        // Partly delivered and partly invoiced: the rest delivered leaves once.
        $d1 = $this->convert($admin, $order, 'delivery_note');
        $this->patchShirtLine($admin, $d1, $ctx['shirt'], '1');
        $this->action($admin, $d1, 'post');
        $i1 = $this->convert($admin, $order, 'invoice');
        $this->patchShirtLine($admin, $i1, $ctx['shirt'], '1');
        $this->action($admin, $i1, 'post');
        self::assertSame([], $this->movements($i1), 'the delivered one is invoiced');
        $d2 = $this->convert($admin, $order, 'delivery_note');
        $this->action($admin, $d2, 'post');
        self::assertSame([['delivery', '-3.0000', '6.0000']], $this->movements($d2));
        foreach ([$i1, $d2, $d1] as $doc) {
            $this->action($admin, $doc, 'cancel');
            self::assertSame(200, $this->responseStatus(), $this->rawBody());
        }
        self::assertSame(['10.0000', '4.0000', '6.0000'], $this->stock($ctx));

        // Invoiced from a delivery note: the delivery note moved the goods, the invoice nothing.
        $delivery2 = $this->convert($admin, $order, 'delivery_note');
        $this->action($admin, $delivery2, 'post');
        $invoice2 = $this->convert($admin, $delivery2, 'invoice');
        self::assertNotSame('', $invoice2, $this->rawBody());
        $this->action($admin, $invoice2, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->movements($invoice2));
        self::assertSame(['6.0000', '0.0000', '6.0000'], $this->stock($ctx));
    }

    public function testWarehouseOnTheDocument(): void
    {
        $ctx = $this->seed();
        $admin = $ctx['admin'];
        $other = $this->seed();
        $ext = (new Warehouse())->setName('Außenlager')->setCode('EXT');
        $ext->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($ext);
        $this->em->flush();
        $extIri = '/v1/warehouses/' . $ext->getId()->toRfc4122();

        // The order's warehouse goes on to its delivery note.
        $order = $this->createDocument($admin, $ctx, 'order', ['warehouse' => $extIri]);
        $this->addLine($admin, $order, ['product' => $this->productIri($ctx['shirt']), 'name' => 'Shirt', 'quantity' => '1', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        $this->action($admin, $order, 'post');
        $delivery = $this->convert($admin, $order, 'delivery_note');
        self::assertSame($ext->getId()->toRfc4122(), $this->reload($delivery)->getWarehouse()?->getId()->toRfc4122());

        // A warehouse of another workspace is refused by the document's rules.
        $doc = $this->reload($delivery);
        $foreign = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->managed($other['ws'])]) ?? (function () use ($other) {
            $w = (new Warehouse())->setName('Fremd')->setCode('FREMD');
            $w->setWorkspace($this->managed($other['ws']));
            $this->em->persist($w);
            $this->em->flush();

            return $w;
        })();
        $doc->setWarehouse($foreign);
        $violations = static::getContainer()->get('validator')->validate($doc);
        self::assertContains('warehouse', array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($violations)));
        $this->em->clear();

        // Refused before the transaction: the entity manager stays usable.
        $short = $this->createDocument($admin, $ctx, 'invoice');
        $this->addLine($admin, $short, ['product' => $this->productIri($ctx['shirt']), 'name' => 'Shirt', 'quantity' => '50', 'unitPriceNet' => '20', 'taxCode' => $this->taxIri($ctx, 'DE-19')]);
        try {
            static::getContainer()->get(\App\Erp\Sales\BusinessDocumentPoster::class)->post($this->reload($short), null);
            self::fail('not enough stock');
        } catch (\App\Erp\Sales\DocumentRuleException) {
        }
        self::assertTrue($this->em->isOpen());
    }

    private function switchInventory(array $ctx, bool $on): void
    {
        // Straight in the table: the listeners' blame would reach for the last request's user.
        $this->em->getConnection()->executeStatement(
            'UPDATE workspace_modules SET enabled = ? WHERE workspace_id = ? AND code = ?',
            [(int) $on, $ctx['ws']->getId()->toBinary(), WorkspaceModuleCode::Inventory->value],
        );
        $this->em->clear();
    }

    /** @return array{0: string, 1: string, 2: string} total, reserved, available */
    private function stock(array $ctx): array
    {
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&product=' . $ctx['shirt']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $row = $this->jsonBody()['member'][0];

        return [$row['total'], $row['reserved'], $row['available']];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function movements(string $docIri): array
    {
        $this->em->clear();
        $doc = $this->em->find(BusinessDocument::class, basename($docIri));
        $rows = $this->em->getRepository(StockMovement::class)->findBy(['document' => $doc], ['createdAt' => 'ASC']);
        usort($rows, static fn (StockMovement $a, StockMovement $b) => [$a->getCreatedAt(), (float) $a->getLevelAfter()] <=> [$b->getCreatedAt(), (float) $b->getLevelAfter()]);

        return array_map(static fn (StockMovement $m) => [$m->getReason()->value, $m->getQuantity(), $m->getLevelAfter()], $rows);
    }

    private function patchShirtLine(User $user, string $docIri, Product $shirt, string $qty): void
    {
        foreach ($this->reload($docIri)->getLines() as $line) {
            if ($line->getProduct()?->getId()->equals($shirt->getId())) {
                $this->apiPatch('/v1/business_document_lines/' . $line->getId()->toRfc4122(), $this->jwt($this->managed($user)), ['quantity' => $qty]);
                self::assertSame(200, $this->responseStatus(), $this->rawBody());
            }
        }
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('dst' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $admin->setPreferredLanguage('de');
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::Inventory] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $this->em->flush();
        $p = (new CompanyProfile())
            ->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setIban('DE89370400440532013000');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $term = (new PaymentTerm())->setCode('T14')->setName('14 Tage netto')->setNetDays(14);
        $term->setWorkspace($ws);
        $this->em->persist($term);
        $this->em->flush();
        $customer = $this->makeCustomer($ws, 'Kunde GmbH')->setCountry('DE')->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin')->setPaymentTerm($term)->setEmail('kunde@example.test');
        $shirt = (new Product())->setName('Shirt')->setSlug('shirt-' . uniqid())->setSku('SHIRT')->setStockQty('10')->setStockTracked(true);
        $shirt->setWorkspace($ws);
        $service = (new Product())->setName('Montage')->setSlug('montage-' . uniqid())->setSku('MONT');
        $service->setWorkspace($ws);
        // Sorts before the shirt: the overview's product filter must pick the right row.
        $cap = (new Product())->setName('Mütze')->setSlug('muetze-' . uniqid())->setSku('CAP')->setStockQty('5')->setStockTracked(true);
        $cap->setWorkspace($ws);
        $this->em->persist($shirt);
        $this->em->persist($cap);
        $this->em->persist($service);
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'customer' => $customer, 'shirt' => $shirt, 'service' => $service];
    }

    /** @param array<string, mixed> $extra */
    private function createDocument(User $user, array $ctx, string $type, array $extra = []): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(array_merge([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . $ctx['customer']->getId()->toRfc4122(),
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

    private function productIri(Product $p): string
    {
        return '/v1/products/' . $p->getId()->toRfc4122();
    }

    private function taxIri(array $ctx, string $code): string
    {
        return '/v1/tax_codes/' . $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => $code])->getId()->toRfc4122();
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
