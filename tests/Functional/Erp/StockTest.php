<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Entity\Enum\StockMovementReason;
use App\Erp\Inventory\StockBooking;
use App\Erp\Inventory\StockLedger;
use App\Erp\Sales\DocumentRuleException;
use Brick\Math\BigDecimal;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E5b — warehouses and the stock journal: switching the module on opens
 * the existing quantities, bookings keep level and article total in step,
 * stock never goes below zero, and the guard keeps other writers out.
 */
final class StockTest extends WebTestCase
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

    public function testModuleOnOpensExistingStock(): void
    {
        $ctx = $this->seed(inventory: false);
        $shirt = $this->product($ctx['ws'], 'Shirt', 'SHIRT', '12.5');
        $cap = $this->product($ctx['ws'], 'Cap', 'CAP', null);
        $mug = $this->product($ctx['ws'], 'Tasse', 'MUG', '0');
        $service = $this->product($ctx['ws'], 'Beratung', 'CONSULT', null);

        $this->enableInventory($ctx['ws']);
        $this->em->clear();

        $warehouses = $this->em->getRepository(Warehouse::class)->findBy(['workspace' => $this->ws($ctx)]);
        self::assertSame([['Hauptlager', 'MAIN', true]], array_map(static fn (Warehouse $w) => [$w->getName(), $w->getCode(), $w->isDefault()], $warehouses));
        $shirt = $this->em->find(Product::class, $shirt->getId());
        self::assertTrue($shirt->isStockTracked());
        self::assertSame('12.5000', $shirt->getStockQty(), 'shops keep seeing the same number');
        $movements = $this->em->getRepository(StockMovement::class)->findBy(['product' => $shirt]);
        self::assertSame([['opening', '12.5000', '12.5000']], array_map(static fn (StockMovement $m) => [$m->getReason()->value, $m->getQuantity(), $m->getLevelAfter()], $movements));
        self::assertFalse($this->em->find(Product::class, $cap->getId())->isStockTracked(), 'no quantity, nothing to track');
        self::assertFalse($this->em->find(Product::class, $mug->getId())->isStockTracked(), 'zero is no stock to carry over');
        self::assertFalse($this->em->find(Product::class, $service->getId())->isStockTracked());

        // Off and on again does not open twice or add a second default warehouse.
        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->ws($ctx), 'code' => WorkspaceModuleCode::Inventory]);
        $module->setEnabled(false);
        $this->em->flush();
        $module->setEnabled(true);
        $this->em->flush();
        self::assertCount(1, $this->em->getRepository(Warehouse::class)->findBy(['workspace' => $this->ws($ctx)]));
        self::assertCount(1, $this->em->getRepository(StockMovement::class)->findBy(['product' => $shirt]));

        // Tracking switched on later: the current quantity is the opening balance.
        $this->apiPatch('/v1/products/' . $cap->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])), ['stockTracked' => true, 'stockQty' => '3']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([['opening', '3.0000']], array_map(static fn (StockMovement $m) => [$m->getReason()->value, $m->getQuantity()], $this->em->getRepository(StockMovement::class)->findBy(['product' => $this->managed($cap)])));
    }

    public function testBookingsTransfersAndRules(): void
    {
        $ctx = $this->seed();
        $main = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->ws($ctx), 'isDefault' => true]);
        self::assertNotNull($main, 'module on creates the default warehouse');
        $shirt = $this->product($ctx['ws'], 'Shirt', 'SHIRT', null);
        $shirt->setStockTracked(true);
        $this->em->flush();
        $member = $this->jwt($this->managed($ctx['member']));
        $owner = $this->jwt($this->managed($ctx['owner']));

        // A second warehouse (inventory.adjust: owner/admin).
        $this->apiRequest('POST', '/v1/warehouses', $member, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Außenlager', 'code' => 'ext'], \JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->responseStatus(), 'members book, they do not set up warehouses');
        $this->apiRequest('POST', '/v1/warehouses', $owner, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Außenlager', 'code' => 'ext'], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('EXT', $this->jsonBody()['code']);
        $ext = $this->em->find(Warehouse::class, basename($this->jsonBody()['@id']));
        $this->apiRequest('POST', '/v1/warehouses', $owner, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Doppelt', 'code' => 'EXT'], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'code taken');

        // Receipt into the default warehouse (no warehouse given), then into EXT.
        $this->book($member, $ctx, $shirt, 'receipt', '10', null, 'Lieferung 4711');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(['10.0000', '10.0000', '10.0000'], [$this->jsonBody()['movements'][0]['quantity'], $this->jsonBody()['movements'][0]['levelAfter'], $this->jsonBody()['stockQty']]);
        self::assertSame($this->iri($main), $this->jsonBody()['movements'][0]['warehouse']);
        $this->book($member, $ctx, $shirt, 'receipt', '2.25', $ext);
        self::assertSame('12.2500', $this->jsonBody()['stockQty']);

        // What a person may not book.
        $this->book($member, $ctx, $shirt, 'receipt', '-1');
        self::assertSame(422, $this->responseStatus(), 'a negative receipt');
        $this->book($member, $ctx, $shirt, 'receipt', '0');
        self::assertSame(422, $this->responseStatus(), 'zero');
        $this->book($member, $ctx, $shirt, 'receipt', '1.00001');
        self::assertSame(422, $this->responseStatus(), 'finer than the journal');
        $this->book($member, $ctx, $shirt, 'delivery', '-1');
        self::assertSame(422, $this->responseStatus(), 'deliveries come from delivery notes');
        $this->book($member, $ctx, $shirt, 'adjustment', '-1');
        self::assertSame(403, $this->responseStatus(), 'corrections need inventory.adjust');
        $this->book($member, $ctx, $shirt, 'receipt', '1', null, null, (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'));
        self::assertSame(422, $this->responseStatus(), 'a future day');
        $this->book($this->jwt($this->managed($ctx['guest'])), $ctx, $shirt, 'receipt', '1');
        self::assertSame(403, $this->responseStatus(), 'guests do not book');

        // Corrections may not take stock below zero; the message says what there is.
        $this->book($owner, $ctx, $shirt, 'adjustment', '-10.5');
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Von „Shirt“ sind im Lager „Hauptlager“ nur 10 vorrätig.', $this->jsonBody()['detail']);
        $this->book($owner, $ctx, $shirt, 'adjustment', '-0.5', null, 'Bruch');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(['9.5000', '11.7500'], [$this->jsonBody()['movements'][0]['levelAfter'], $this->jsonBody()['stockQty']]);

        // Transfer: two legs with one id, total unchanged; not more than there is.
        $this->transfer($member, $ctx, $shirt, $main, $ext, '4');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $legs = $this->jsonBody()['movements'];
        self::assertSame([['-4.0000', '5.5000'], ['4.0000', '6.2500']], array_map(static fn (array $m) => [$m['quantity'], $m['levelAfter']], $legs));
        self::assertSame($legs[0]['transferId'], $legs[1]['transferId']);
        self::assertNotNull($legs[0]['transferId']);
        self::assertSame('11.7500', $this->jsonBody()['stockQty']);
        $this->transfer($member, $ctx, $shirt, $main, $ext, '6');
        self::assertSame(422, $this->responseStatus(), 'more than the source holds');
        $this->transfer($member, $ctx, $shirt, $main, $main, '1');
        self::assertSame(422, $this->responseStatus(), 'the same warehouse');
        $this->transfer($member, $ctx, $shirt, $main, $ext, '-1');
        self::assertSame(422, $this->responseStatus(), 'a negative transfer');

        // Nothing of the refused transfer was written.
        $this->em->clear();
        $levels = [];
        foreach ($this->em->getRepository(StockLevel::class)->findBy(['product' => $shirt->getId()]) as $l) {
            $levels[$l->getWarehouse()->getCode()] = $l->getQuantity();
        }
        ksort($levels);
        self::assertSame(['EXT' => '6.2500', 'MAIN' => '5.5000'], $levels);
        self::assertSame('11.7500', $this->em->find(Product::class, $shirt->getId())->getStockQty());
        self::assertCount(5, $this->em->getRepository(StockMovement::class)->findBy(['product' => $shirt->getId()]), 'two receipts, a correction, two transfer legs');

        // The stock list.
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&q=shi', $member);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $row = $this->jsonBody()['member'][0];
        self::assertSame([1, 'Shirt', '11.7500', '5.5000', '6.2500'], [$this->jsonBody()['totalItems'], $row['name'], $row['total'], $row['levels'][$this->iri($main)], $row['levels'][$this->iri($ext)]]);
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&q=nothing', $member);
        self::assertSame(0, $this->jsonBody()['totalItems']);

        // The journal as a resource, newest first.
        $this->apiGet('/v1/stock_movements?product=' . $shirt->getId()->toRfc4122(), $member);
        self::assertSame(5, $this->jsonBody()['totalItems']);

        // Other workspaces and a module that is off see nothing.
        $other = $this->seed();
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($other['owner'])));
        self::assertSame(404, $this->responseStatus());
        $this->book($this->jwt($this->managed($other['owner'])), $ctx, $shirt, 'receipt', '1');
        self::assertSame(404, $this->responseStatus());
        $otherWh = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->managed($other['ws'])]);
        $this->book($member, $ctx, $shirt, 'receipt', '1', $otherWh);
        self::assertSame(422, $this->responseStatus(), 'a warehouse of another workspace');
        self::assertSame('Wähle ein Lager.', $this->jsonBody()['detail']);

        // Module switched off: the workspace has no stock pages.
        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->ws($ctx), 'code' => WorkspaceModuleCode::Inventory]);
        $module->setEnabled(false);
        $this->em->flush();
        $this->apiGet('/v1/stock_overview?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(404, $this->responseStatus());
    }

    public function testGuard(): void
    {
        $ctx = $this->seed();
        $owner = $this->jwt($this->managed($ctx['owner']));
        $main = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->ws($ctx), 'isDefault' => true]);
        $shirt = $this->product($ctx['ws'], 'Shirt', 'SHIRT', null);
        $shirt->setStockTracked(true);
        $this->em->flush();
        $untracked = $this->product($ctx['ws'], 'Poster', 'POSTER', '5');

        $this->book($owner, $ctx, $untracked, 'receipt', '1');
        self::assertSame(422, $this->responseStatus(), 'stock is not tracked');
        $this->apiPatch('/v1/products/' . $untracked->getId()->toRfc4122(), $owner, ['stockQty' => '7']);
        self::assertSame(200, $this->responseStatus(), 'an untracked article keeps its free field');

        $this->book($owner, $ctx, $shirt, 'receipt', '5');
        $this->apiPatch('/v1/products/' . $shirt->getId()->toRfc4122(), $owner, ['stockQty' => '99']);
        self::assertSame(409, $this->responseStatus(), 'the journal owns the number');
        self::assertStringContainsString('Lagerbuchungen', $this->jsonBody()['detail']);
        $this->apiPatch('/v1/products/' . $shirt->getId()->toRfc4122(), $owner, ['stockTracked' => false]);
        self::assertSame(409, $this->responseStatus(), 'not while there is stock');
        $this->apiRequest('DELETE', '/v1/products/' . $shirt->getId()->toRfc4122(), $owner);
        self::assertSame(409, $this->responseStatus(), 'no trash while there is stock');

        // The default mark moves; the default and a full warehouse stay on.
        $this->apiPatch($this->iri($main), $owner, ['active' => false]);
        self::assertSame(409, $this->responseStatus(), 'the default stays on');
        $this->apiPatch($this->iri($main), $owner, ['isDefault' => false]);
        self::assertSame(409, $this->responseStatus(), 'the mark moves by setting another');
        $this->apiRequest('POST', '/v1/warehouses', $owner, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Neu', 'code' => 'NEW', 'isDefault' => true], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $new = $this->jsonBody()['@id'];
        $this->em->clear();
        self::assertFalse($this->em->find(Warehouse::class, $main->getId())->isDefault(), 'the mark left the old default');
        $this->apiGet('/v1/warehouses?workspace=' . $ctx['ws']->getId()->toRfc4122(), $owner);
        self::assertSame([[$new, true], [$this->iri($main), false]], array_map(static fn (array $w) => [$w['@id'], $w['isDefault']], $this->jsonBody()['member']));
        $this->apiPatch($this->iri($main), $owner, ['active' => false]);
        self::assertSame(409, $this->responseStatus(), 'it still holds stock');
        $this->apiPatch($new, $owner, ['active' => false]);
        self::assertSame(409, $this->responseStatus(), 'the new default is empty but stays on');
        self::assertStringContainsString('Standardlager', $this->jsonBody()['detail']);

        // Emptied, everything is allowed again.
        $this->book($owner, $ctx, $shirt, 'adjustment', '-5', $main);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->apiPatch($this->iri($main), $owner, ['active' => false]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->book($owner, $ctx, $shirt, 'receipt', '1', $main);
        self::assertSame(422, $this->responseStatus(), 'a switched-off warehouse');
        $this->apiPatch('/v1/products/' . $shirt->getId()->toRfc4122(), $owner, ['stockTracked' => false]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->apiPatch('/v1/products/' . $shirt->getId()->toRfc4122(), $owner, ['stockQty' => '4']);
        self::assertSame(200, $this->responseStatus(), 'untracked again: the field is free');
    }

    public function testLedgerBooksSetsAtomically(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $main = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->ws($ctx), 'isDefault' => true]);
        $foreign = $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $this->managed($other['ws']), 'isDefault' => true]);
        $shirt = $this->product($ctx['ws'], 'Shirt', 'SHIRT', null);
        $shirt->setStockTracked(true);
        $this->em->flush();
        /** @var StockLedger $ledger */
        $ledger = static::getContainer()->get(StockLedger::class);
        $today = new \DateTimeImmutable('today');
        $book = static fn (Warehouse $w, string $q, StockMovementReason $r = StockMovementReason::Receipt) => new StockBooking($shirt, $w, BigDecimal::of($q), $r, $today);

        // Two lines on the same level in one call (a delivery note with the article twice): one level row, running sum.
        $movements = $ledger->book([$book($main, '3'), $book($main, '-1', StockMovementReason::Adjustment)], null);
        self::assertSame(['3.0000', '2.0000'], array_map(static fn (StockMovement $m) => $m->getLevelAfter(), $movements));
        self::assertCount(1, $this->em->getRepository(StockLevel::class)->findBy(['product' => $shirt]));
        self::assertSame('2.0000', $shirt->getStockQty());

        // A refused set leaves no open transaction and nothing written.
        $conn = $this->em->getConnection();
        $depth = $conn->getTransactionNestingLevel();
        try {
            $ledger->book([$book($main, '1'), $book($main, '-5', StockMovementReason::Adjustment)], null);
            self::fail('more out than in stock');
        } catch (DocumentRuleException) {
        }
        self::assertSame($depth, $conn->getTransactionNestingLevel());
        self::assertSame('2.0000', $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $shirt])->getQuantity());

        try {
            $ledger->book([$book($foreign, '1')], null);
            self::fail('a warehouse of another workspace');
        } catch (DocumentRuleException $e) {
            self::assertSame('This warehouse belongs to another workspace.', $e->getMessage());
        }
    }

    private function seed(bool $inventory = true): array
    {
        $ws = $this->makeWorkspace('stk' . bin2hex(random_bytes(3)));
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
        if ($inventory) {
            $this->enableInventory($ws);
        }

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'guest' => $guest];
    }

    private function enableInventory(Workspace $ws): void
    {
        $m = (new WorkspaceModule())->setCode(WorkspaceModuleCode::Inventory);
        $m->setWorkspace($this->managed($ws));
        $this->em->persist($m);
        $this->em->flush();
    }

    private function product(Workspace $ws, string $name, string $sku, ?string $stock): Product
    {
        $p = (new Product())->setName($name)->setSlug(strtolower($sku) . '-' . uniqid())->setSku($sku)->setStockQty($stock);
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function book(string $jwt, array $ctx, Product $product, string $reason, string $qty, ?Warehouse $warehouse = null, ?string $note = null, ?string $bookedOn = null): void
    {
        $this->apiRequest('POST', '/v1/stock_movements', $jwt, ['CONTENT_TYPE' => 'application/json'], json_encode(array_filter([
            'workspace' => $this->wsIri($ctx['ws']),
            'product' => '/v1/products/' . $product->getId()->toRfc4122(),
            'warehouse' => $warehouse !== null ? $this->iri($warehouse) : null,
            'quantity' => $qty,
            'reason' => $reason,
            'note' => $note,
            'bookedOn' => $bookedOn,
        ], static fn ($v) => $v !== null), \JSON_THROW_ON_ERROR));
    }

    private function transfer(string $jwt, array $ctx, Product $product, Warehouse $from, Warehouse $to, string $qty): void
    {
        $this->apiRequest('POST', '/v1/stock_transfers', $jwt, ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => $this->wsIri($ctx['ws']),
            'product' => '/v1/products/' . $product->getId()->toRfc4122(),
            'from' => $this->iri($from),
            'to' => $this->iri($to),
            'quantity' => $qty,
        ], \JSON_THROW_ON_ERROR));
    }

    private function ws(array $ctx): Workspace
    {
        return $this->managed($ctx['ws']);
    }

    private function iri(Warehouse $w): string
    {
        return '/v1/warehouses/' . $w->getId()->toRfc4122();
    }

    private function wsIri(Workspace $ws): string
    {
        return '/v1/workspaces/' . $ws->getId()->toRfc4122();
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
