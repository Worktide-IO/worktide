<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E5d — stocktakes: start with the expected levels, count, post the
 * differences against the stock at posting, then frozen.
 */
final class StocktakeTest extends WebTestCase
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

    public function testCountAndPost(): void
    {
        $ctx = $this->seed();
        $owner = $this->jwt($this->managed($ctx['owner']));
        $member = $this->jwt($this->managed($ctx['member']));
        $shirt = $this->product($ctx['ws'], 'Shirt', 'SHIRT', '10', true);
        $cap = $this->product($ctx['ws'], 'Mütze', 'CAP', '5', true);
        $this->product($ctx['ws'], 'Montage', 'MONT', null, false);
        $sock = $this->product($ctx['ws'], 'Socke', 'SOCK', '3', false);
        $main = $this->iri('warehouses', $this->em->getRepository(\App\Entity\Warehouse::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'isDefault' => true]));
        $wsIri = '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122();

        // Starting a count is a correction right.
        $this->post('/v1/stocktakes', $member, ['workspace' => $wsIri, 'warehouse' => $main]);
        self::assertSame(403, $this->responseStatus());
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $main, 'note' => 'Jahresinventur']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $st = $this->jsonBody();
        self::assertSame(['draft', 2, 0, 'Jahresinventur'], [$st['status'], $st['lines'], $st['counted'], $st['note']], 'tracked articles only');
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $main]);
        self::assertSame(409, $this->responseStatus());
        self::assertSame('Für dieses Lager läuft schon eine Inventur.', $this->jsonBody()['detail']);

        $lines = $this->lines($st['id'], $owner);
        self::assertSame([['Mütze', '5.0000', null], ['Shirt', '10.0000', null]], array_map(static fn ($l) => [$l['name'], $l['expected'], $l['counted']], $lines));
        $byName = array_column($lines, null, 'name');

        // Counting is a booking right; only zero or more.
        $this->apiPatch('/v1/stocktake_lines/' . $byName['Shirt']['id'], $member, ['counted' => '-1']);
        self::assertSame(422, $this->responseStatus());
        $this->apiPatch('/v1/stocktake_lines/' . $byName['Shirt']['id'], $member, ['counted' => '8']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->apiPatch('/v1/stocktake_lines/' . $byName['Shirt']['id'], $this->jwt($this->managed($ctx['guest'])), ['counted' => '9']);
        self::assertSame(403, $this->responseStatus());

        // A receipt while counting: the count wins, the difference follows the stock.
        $this->post('/v1/stock_movements', $member, ['workspace' => $wsIri, 'product' => $this->iri('products', $shirt), 'quantity' => '2', 'reason' => 'receipt']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $moved = $this->lines($st['id'], $owner, 'moved');
        self::assertSame([['Shirt', '10.0000', '12.0000', '8.0000', '-4.0000']], array_map(static fn ($l) => [$l['name'], $l['expected'], $l['current'], $l['counted'], $l['difference']], $moved));
        self::assertSame(['Mütze'], array_column($this->lines($st['id'], $owner, 'uncounted'), 'name'));
        self::assertSame(['Shirt'], array_column($this->lines($st['id'], $owner, 'differences'), 'name'));
        self::assertSame(['Shirt'], array_column($this->lines($st['id'], $owner, 'all', 'shirt'), 'name'), 'search');

        // Tracked since the start: refresh brings it in.
        $this->apiPatch($this->iri('products', $sock), $owner, ['stockTracked' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->post('/v1/stocktakes/' . $st['id'] . '/refresh', $owner, []);
        self::assertSame([1, 3], [$this->jsonBody()['added'], $this->jsonBody()['lines']]);

        // Posting: a correction right, not for a future day.
        $this->post('/v1/stocktakes/' . $st['id'] . '/post', $member, []);
        self::assertSame(403, $this->responseStatus());
        $this->post('/v1/stocktakes/' . $st['id'] . '/post', $owner, ['countedOn' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d')]);
        self::assertSame(422, $this->responseStatus());
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');
        $this->post('/v1/stocktakes/' . $st['id'] . '/post', $owner, ['countedOn' => $yesterday]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(['posted', 1, $yesterday], [$this->jsonBody()['status'], $this->jsonBody()['movements'], $this->jsonBody()['countedOn']]);
        self::assertSame(['8.0000', '5.0000'], [$this->level($shirt), $this->level($cap)], 'uncounted stays');
        $m = $this->em->getRepository(StockMovement::class)->findOneBy(['product' => $this->managed($shirt), 'reason' => StockMovementReason::Stocktake]);
        self::assertSame(['-4.0000', $st['id'], $yesterday], [$m->getQuantity(), $m->getStocktakeId(), $m->getBookedOn()->format('Y-m-d')]);
        self::assertSame([['Shirt', '-4.0000']], array_map(static fn ($l) => [$l['name'], $l['difference']], $this->lines($st['id'], $owner, 'differences')));

        // Frozen.
        $this->apiPatch('/v1/stocktake_lines/' . $byName['Mütze']['id'], $member, ['counted' => '1']);
        self::assertSame(409, $this->responseStatus());
        $this->post('/v1/stocktakes/' . $st['id'] . '/post', $owner, []);
        self::assertSame(409, $this->responseStatus());
        self::assertSame('Die Inventur ist schon gebucht.', $this->jsonBody()['detail']);
        $this->apiRequest('DELETE', '/v1/stocktakes/' . $st['id'], $owner);
        self::assertSame(409, $this->responseStatus());

        // Second count: nothing counted refuses, "uncounted = zero" empties the shelf.
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $main]);
        $st2 = $this->jsonBody()['id'];
        $this->post('/v1/stocktakes/' . $st2 . '/post', $owner, []);
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Zähle vor dem Buchen mindestens einen Artikel.', $this->jsonBody()['detail']);
        $this->post('/v1/stocktakes/' . $st2 . '/post', $owner, ['uncountedAsZero' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(3, $this->jsonBody()['movements']);
        self::assertSame(['0.0000', '0.0000'], [$this->level($shirt), $this->level($cap)]);

        $this->apiGet('/v1/stocktakes?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame([$st2, $st['id']], array_column($this->jsonBody()['member'], 'id'), 'newest first');
    }

    public function testDiscardAndAccess(): void
    {
        $ctx = $this->seed();
        $owner = $this->jwt($this->managed($ctx['owner']));
        $this->product($ctx['ws'], 'Shirt', 'SHIRT', '10', true);
        $main = $this->iri('warehouses', $this->em->getRepository(\App\Entity\Warehouse::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'isDefault' => true]));
        $wsIri = '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122();
        // Only an active warehouse of this workspace.
        $other = $this->seed();
        $foreign = $this->iri('warehouses', $this->em->getRepository(\App\Entity\Warehouse::class)->findOneBy(['workspace' => $this->managed($other['ws'])]));
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $foreign]);
        self::assertSame([422, 'Wähle ein Lager.'], [$this->responseStatus(), $this->jsonBody()['detail']]);
        $this->em->clear();
        $off = (new \App\Entity\Warehouse())->setName('Altlager')->setCode('OLD')->setActive(false);
        $off->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($off);
        $this->em->flush();
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $this->iri('warehouses', $off)]);
        self::assertSame([422, 'Das Lager „Altlager“ ist ausgeschaltet.'], [$this->responseStatus(), $this->jsonBody()['detail']]);

        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $main]);
        $id = $this->jsonBody()['id'];

        $stranger = $this->makeUser('stranger-' . uniqid() . '@example.test');
        $this->em->flush();
        $this->apiGet('/v1/stocktakes/' . $id, $this->jwt($stranger));
        self::assertSame(404, $this->responseStatus());

        $this->apiRequest('DELETE', '/v1/stocktakes/' . $id, $this->jwt($this->managed($ctx['member'])));
        self::assertSame(403, $this->responseStatus());
        $this->apiRequest('DELETE', '/v1/stocktakes/' . $id, $owner);
        self::assertSame(204, $this->responseStatus());
        $this->apiGet('/v1/stocktakes/' . $id, $owner);
        self::assertSame(404, $this->responseStatus());

        // Start again (the draft is gone), then the module goes off: no stocktake pages.
        $this->post('/v1/stocktakes', $owner, ['workspace' => $wsIri, 'warehouse' => $main]);
        self::assertSame(201, $this->responseStatus());
        $this->em->getConnection()->executeStatement('UPDATE workspace_modules SET enabled = 0 WHERE workspace_id = ? AND code = ?', [$ctx['ws']->getId()->toBinary(), WorkspaceModuleCode::Inventory->value]);
        $this->apiGet('/v1/stocktakes?workspace=' . $ctx['ws']->getId()->toRfc4122(), $owner);
        self::assertSame(404, $this->responseStatus());
    }

    /** @return list<array<string, mixed>> */
    private function lines(string $id, string $token, string $show = 'all', string $q = ''): array
    {
        $this->apiGet('/v1/stocktakes/' . $id . '/lines?show=' . $show . '&q=' . urlencode($q), $token);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return $this->jsonBody()['member'];
    }

    /** @param array<string, mixed> $body */
    private function post(string $uri, string $token, array $body): void
    {
        $this->apiRequest('POST', $uri, $token, ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function level(Product $p): string
    {
        $this->em->clear();

        return $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $p->getId()])?->getQuantity() ?? '0.0000';
    }

    private function iri(string $resource, object $e): string
    {
        return '/v1/' . $resource . '/' . $e->getId()->toRfc4122();
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('stt' . bin2hex(random_bytes(3)));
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
        $m = (new WorkspaceModule())->setCode(WorkspaceModuleCode::Inventory);
        $m->setWorkspace($ws);
        $this->em->persist($m);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'guest' => $guest];
    }

    private function product(Workspace $ws, string $name, string $sku, ?string $stock, bool $tracked): Product
    {
        $this->em->clear();
        $p = (new Product())->setName($name)->setSlug(strtolower($sku) . '-' . uniqid())->setSku($sku)->setStockQty($stock)->setStockTracked($tracked);
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
