<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Erp\Inventory\DocumentStock;
use App\Erp\Inventory\StockBooking;
use App\Erp\Inventory\StockLedger;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Stock bookings and the stock list (erp-plan 2.5, E5b). Journal, levels and
 * warehouses are read as plain resources; everything that moves stock goes
 * through StockLedger from here.
 *
 * POST /v1/stock_movements  {workspace, product, warehouse?, quantity, reason: receipt|return|adjustment, note?, bookedOn?}
 *      receipts and returns take a positive quantity; a correction is signed.
 * POST /v1/stock_transfers  {workspace, product, from, to, quantity, note?, bookedOn?}
 * GET  /v1/stock_overview?workspace=…&q=&product=&page=&itemsPerPage=
 *      tracked articles with their level per warehouse, in total, reserved
 *      by posted orders (E5c), available and on order (E6b).
 *
 * Unknown workspace, no access or module off → 404; missing capability → 403
 * (inventory.book for receipts, returns and transfers, inventory.adjust for
 * corrections).
 */
final class StockController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly StockLedger $ledger,
        private readonly DocumentStock $documents,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/stock_movements', name: 'api_stock_movement_book', methods: ['POST'])]
    public function book(Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $ws = $this->workspace($body['workspace'] ?? null);
        $reason = \is_string($body['reason'] ?? null) ? StockMovementReason::tryFrom($body['reason']) : null;
        if ($reason === null || !\in_array($reason, StockMovementReason::manual(), true)) {
            return $this->problem(422, 'Choose a receipt, a return or a correction.');
        }
        $this->assertCapability($ws, $reason);

        $product = $this->product($ws, $body['product'] ?? null);
        if ($product instanceof JsonResponse) {
            return $product;
        }
        $warehouse = $this->warehouse($ws, $body['warehouse'] ?? null);
        if ($warehouse instanceof JsonResponse) {
            return $warehouse;
        }
        $quantity = StockLedger::parse($body['quantity'] ?? null);
        if ($quantity === null || $quantity->isZero()) {
            return $this->problem(422, 'Enter a quantity other than zero.');
        }
        if ($reason->onlyIncoming() && $quantity->isNegative()) {
            return $this->problem(422, 'Receipts and returns add stock; enter a positive quantity.');
        }
        $bookedOn = $this->bookedOn($body['bookedOn'] ?? null);
        if ($bookedOn instanceof JsonResponse) {
            return $bookedOn;
        }

        try {
            $movements = $this->ledger->book([
                new StockBooking($product, $warehouse, $quantity, $reason, $bookedOn, null, self::text($body['note'] ?? null, 500)),
            ], $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(['movements' => array_map(self::movement(...), $movements), 'stockQty' => $product->getStockQty()], 201);
    }

    #[Route(path: '/v1/stock_transfers', name: 'api_stock_transfer', methods: ['POST'])]
    public function transfer(Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $ws = $this->workspace($body['workspace'] ?? null);
        $this->assertCapability($ws, StockMovementReason::Transfer);

        $product = $this->product($ws, $body['product'] ?? null);
        if ($product instanceof JsonResponse) {
            return $product;
        }
        $from = $this->warehouse($ws, $body['from'] ?? null, required: true);
        if ($from instanceof JsonResponse) {
            return $from;
        }
        $to = $this->warehouse($ws, $body['to'] ?? null, required: true);
        if ($to instanceof JsonResponse) {
            return $to;
        }
        if ($from === $to) {
            return $this->problem(422, 'Choose two different warehouses.');
        }
        $quantity = StockLedger::parse($body['quantity'] ?? null);
        if ($quantity === null || !$quantity->isPositive()) {
            return $this->problem(422, 'Enter the quantity to move as a positive number.');
        }
        $bookedOn = $this->bookedOn($body['bookedOn'] ?? null);
        if ($bookedOn instanceof JsonResponse) {
            return $bookedOn;
        }
        $note = self::text($body['note'] ?? null, 500);
        $transferId = Uuid::v7();

        try {
            $movements = $this->ledger->book([
                new StockBooking($product, $from, $quantity->negated(), StockMovementReason::Transfer, $bookedOn, null, $note, $transferId),
                new StockBooking($product, $to, $quantity, StockMovementReason::Transfer, $bookedOn, null, $note, $transferId),
            ], $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(['movements' => array_map(self::movement(...), $movements), 'stockQty' => $product->getStockQty()], 201);
    }

    #[Route(path: '/v1/stock_overview', name: 'api_stock_overview', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $this->user();
        $ws = $this->workspace($request->query->get('workspace'));
        $page = max(1, $request->query->getInt('page', 1));
        $perPage = min(200, max(1, $request->query->getInt('itemsPerPage', 50)));
        $q = trim((string) $request->query->get('q', ''));

        $conn = $this->em->getConnection();
        $where = 'p.workspace_id = :ws AND p.deleted_at IS NULL AND p.stock_tracked = 1';
        $params = ['ws' => $ws->getId()->toBinary()];
        if ($q !== '') {
            $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q)';
            $params['q'] = '%'.addcslashes($q, '%_\\').'%';
        }
        $only = basename((string) $request->query->get('product', ''));
        if (Uuid::isValid($only)) {
            $where .= ' AND p.id = :only';
            $params['only'] = Uuid::fromString($only)->toBinary();
        }
        $total = (int) $conn->fetchOne("SELECT COUNT(*) FROM products p WHERE {$where}", $params);
        $rows = $conn->fetchAllAssociative(
            "SELECT p.id, p.name, p.sku, p.unit, p.stock_qty FROM products p WHERE {$where} ORDER BY p.name, p.id LIMIT {$perPage} OFFSET ".(($page - 1) * $perPage),
            $params,
        );

        $reserved = $this->documents->reserved(array_column($rows, 'id'));
        $onOrder = $this->documents->onOrder(array_column($rows, 'id'));
        $levels = [];
        if ($rows !== []) {
            foreach ($conn->fetchAllAssociative(
                'SELECT product_id, warehouse_id, quantity FROM stock_levels WHERE product_id IN (?)',
                [array_column($rows, 'id')],
                [ArrayParameterType::BINARY],
            ) as $l) {
                $levels[$l['product_id']]['/v1/warehouses/'.Uuid::fromBinary($l['warehouse_id'])->toRfc4122()] = $l['quantity'];
            }
        }

        return new JsonResponse([
            'totalItems' => $total,
            'member' => array_map(static function (array $r) use ($levels, $reserved, $onOrder): array {
                $id = Uuid::fromBinary($r['id'])->toRfc4122();
                $stock = BigDecimal::of($r['stock_qty'] ?? '0');
                $held = BigDecimal::of($reserved[$r['id']] ?? '0');

                return [
                    'product' => '/v1/products/'.$id,
                    'id' => $id,
                    'name' => $r['name'],
                    'sku' => $r['sku'],
                    'unit' => $r['unit'],
                    'total' => $r['stock_qty'] ?? '0.0000',
                    'reserved' => StockLedger::format($held),
                    // May be negative: more ordered than in stock (back order).
                    'available' => StockLedger::format($stock->minus($held)),
                    // Expected from posted purchase orders (E6b).
                    'onOrder' => StockLedger::format(BigDecimal::of($onOrder[$r['id']] ?? '0')),
                    'levels' => (object) ($levels[$r['id']] ?? []),
                ];
            }, $rows),
        ]);
    }

    /** @return array<string, mixed> */
    private static function movement(StockMovement $m): array
    {
        return [
            '@id' => '/v1/stock_movements/'.$m->getId()->toRfc4122(),
            'product' => '/v1/products/'.$m->getProduct()->getId()->toRfc4122(),
            'warehouse' => '/v1/warehouses/'.$m->getWarehouse()->getId()->toRfc4122(),
            'quantity' => $m->getQuantity(),
            'levelAfter' => $m->getLevelAfter(),
            'reason' => $m->getReason()->value,
            'bookedOn' => $m->getBookedOn()->format('Y-m-d'),
            'transferId' => $m->getTransferId()?->toRfc4122(),
            'note' => $m->getNote(),
        ];
    }

    private function workspace(mixed $raw): Workspace
    {
        $ws = $this->find(Workspace::class, $raw);
        if ($ws === null || !$this->security->isGranted(WorktidePermission::VIEW, $ws) || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Inventory)) {
            throw new NotFoundHttpException('Workspace not found.');
        }

        return $ws;
    }

    private function assertCapability(Workspace $ws, StockMovementReason $reason): void
    {
        if (!$this->security->isGranted($reason->capability()->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to book this kind of stock movement in this workspace.');
        }
    }

    private function product(Workspace $ws, mixed $raw): Product|JsonResponse
    {
        $product = $this->find(Product::class, $raw);
        if ($product === null || $product->getWorkspace() !== $ws || $product->getDeletedAt() !== null) {
            return $this->problem(422, 'Unknown article.');
        }

        return $product;
    }

    private function warehouse(Workspace $ws, mixed $raw, bool $required = false): Warehouse|JsonResponse
    {
        if (($raw === null || $raw === '') && !$required) {
            return $this->ledger->defaultWarehouse($ws) ?? $this->problem(422, 'Choose a warehouse.');
        }
        $warehouse = $this->find(Warehouse::class, $raw);
        if ($warehouse === null || $warehouse->getWorkspace() !== $ws) {
            return $this->problem(422, 'Choose a warehouse.');
        }

        return $warehouse;
    }

    private function bookedOn(mixed $raw): \DateTimeImmutable|JsonResponse
    {
        if ($raw === null || $raw === '') {
            return new \DateTimeImmutable('today');
        }
        $day = \is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10))
            : false;
        if ($day === false) {
            return $this->problem(422, 'Enter the booking day as a date.');
        }
        if ($day > new \DateTimeImmutable('today')) {
            return $this->problem(422, 'Stock cannot be booked for a future day.');
        }

        return $day;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function find(string $class, mixed $raw): ?object
    {
        $id = \is_string($raw) ? basename($raw) : '';

        return Uuid::isValid($id) ? $this->em->find($class, Uuid::fromString($id)) : null;
    }

    /** @return array<string, mixed>|JsonResponse */
    private function body(Request $request): array|JsonResponse
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'Send a JSON body.');
        }
    }

    private static function text(mixed $raw, int $max): ?string
    {
        if (!\is_string($raw) || trim($raw) === '') {
            return null;
        }

        return mb_substr(trim($raw), 0, $max);
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    /** @param array<string, string> $parameters */
    private function problem(int $status, string $template, array $parameters = []): JsonResponse
    {
        return new JsonResponse([
            '@type' => 'Error',
            'title' => 'An error occurred',
            'status' => $status,
            'detail' => $this->translator->trans($template, $parameters, 'validators'),
        ], $status);
    }
}
