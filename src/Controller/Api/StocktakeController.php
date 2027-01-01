<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Stocktake;
use App\Entity\StocktakeLine;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Erp\Inventory\StockLedger;
use App\Erp\Inventory\Stocktaking;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Stocktakes (erp-plan 2.5, E5d).
 *
 * GET    /v1/stocktakes?workspace=…              list, newest first
 * POST   /v1/stocktakes {workspace, warehouse, note?}          start (inventory.adjust)
 * GET    /v1/stocktakes/{id}                      head with counts
 * GET    /v1/stocktakes/{id}/lines?q=&show=all|uncounted|differences|moved&page=&itemsPerPage=
 * POST   /v1/stocktakes/{id}/refresh              add lines for articles tracked since (inventory.adjust)
 * POST   /v1/stocktakes/{id}/post {countedOn?, uncountedAsZero?}  book differences (inventory.adjust)
 * DELETE /v1/stocktakes/{id}                      discard a draft (inventory.adjust)
 * PATCH  /v1/stocktake_lines/{id} {counted}       enter a count, null clears (inventory.book)
 *
 * No access or module off → 404, missing capability → 403, rules → 422/409.
 */
final class StocktakeController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly Stocktaking $stocktaking,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/stocktakes', name: 'api_stocktake_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));
        /** @var list<Stocktake> $rows */
        $rows = $this->em->getRepository(Stocktake::class)->findBy(['workspace' => $ws], ['createdAt' => 'DESC', 'id' => 'DESC'], 100);

        return new JsonResponse(['member' => array_map($this->head(...), $rows)]);
    }

    #[Route(path: '/v1/stocktakes', name: 'api_stocktake_start', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $ws = $this->workspace($body['workspace'] ?? null);
        $this->assertCan($ws, Capability::InventoryAdjust);
        $warehouse = $this->find(Warehouse::class, $body['warehouse'] ?? null);
        if (!$warehouse instanceof Warehouse || $warehouse->getWorkspace() !== $ws) {
            return $this->problem(422, 'Choose a warehouse.');
        }
        try {
            $stocktake = $this->stocktaking->start($warehouse, $this->user(), self::text($body['note'] ?? null, 500));
        } catch (DocumentRuleException $e) {
            return $this->rule($e);
        }

        return new JsonResponse($this->head($stocktake), 201);
    }

    #[Route(path: '/v1/stocktakes/{id}', name: 'api_stocktake_get', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function get(string $id): JsonResponse
    {
        return new JsonResponse($this->head($this->stocktake($id)));
    }

    #[Route(path: '/v1/stocktakes/{id}/lines', name: 'api_stocktake_lines', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function lines(string $id, Request $request): JsonResponse
    {
        $stocktake = $this->stocktake($id);
        $page = max(1, $request->query->getInt('page', 1));
        $size = min(200, max(1, $request->query->getInt('itemsPerPage', 50)));
        $q = trim((string) $request->query->get('q', ''));
        $show = (string) $request->query->get('show', 'all');

        $where = 'l.stocktake_id = :st';
        $params = ['st' => $stocktake->getId()->toBinary(), 'wh' => $stocktake->getWarehouse()->getId()->toBinary()];
        if ($q !== '') {
            $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q OR p.gtin = :exact)';
            $params['q'] = '%'.addcslashes($q, '%_\\').'%';
            $params['exact'] = $q;
        }
        $current = 'COALESCE(sl.quantity, 0)';
        $where .= match ($show) {
            'uncounted' => ' AND l.counted IS NULL',
            'differences' => $stocktake->isDraft() ? " AND l.counted IS NOT NULL AND l.counted <> $current" : ' AND l.booked <> 0',
            'moved' => " AND l.expected <> $current",
            default => '',
        };
        $from = "FROM stocktake_lines l JOIN products p ON p.id = l.product_id
                 LEFT JOIN stock_levels sl ON sl.product_id = l.product_id AND sl.warehouse_id = :wh
                WHERE $where";
        $conn = $this->em->getConnection();
        $total = (int) $conn->fetchOne("SELECT COUNT(*) $from", $params);
        $rows = $conn->fetchAllAssociative(
            "SELECT l.id, p.id AS product_id, p.name, p.sku, p.unit, l.expected, l.counted, l.booked, $current AS current $from
              ORDER BY p.name ASC, p.sku ASC LIMIT $size OFFSET ".(($page - 1) * $size),
            $params,
        );

        return new JsonResponse([
            'totalItems' => $total,
            'member' => array_map(static function (array $r): array {
                $current = StockLedger::format(BigDecimal::of((string) $r['current']));

                return [
                    'id' => Uuid::fromBinary($r['id'])->toRfc4122(),
                    'product' => '/v1/products/'.Uuid::fromBinary($r['product_id'])->toRfc4122(),
                    'name' => $r['name'],
                    'sku' => $r['sku'],
                    'unit' => $r['unit'] ?? 'C62',
                    'expected' => $r['expected'],
                    'current' => $current,
                    'counted' => $r['counted'],
                    // What posting would book now; after posting what it booked.
                    'difference' => $r['booked'] ?? ($r['counted'] === null ? null : StockLedger::format(BigDecimal::of((string) $r['counted'])->minus($current))),
                ];
            }, $rows),
        ]);
    }

    #[Route(path: '/v1/stocktakes/{id}/refresh', name: 'api_stocktake_refresh', methods: ['POST'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function refresh(string $id): JsonResponse
    {
        $stocktake = $this->stocktake($id);
        $this->assertCan($stocktake->getWorkspace(), Capability::InventoryAdjust);
        try {
            $added = $this->stocktaking->refresh($stocktake);
        } catch (DocumentRuleException $e) {
            return $this->rule($e);
        }

        return new JsonResponse(['added' => $added] + $this->head($stocktake));
    }

    #[Route(path: '/v1/stocktakes/{id}/post', name: 'api_stocktake_post', methods: ['POST'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function post(string $id, Request $request): JsonResponse
    {
        $stocktake = $this->stocktake($id);
        $this->assertCan($stocktake->getWorkspace(), Capability::InventoryAdjust);
        $body = $this->body($request);
        $raw = $body['countedOn'] ?? null;
        $day = $raw === null || $raw === '' ? new \DateTimeImmutable('today')
            : (\is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10)) : false);
        if ($day === false) {
            return $this->problem(422, 'Enter the counting day as a date.');
        }
        if ($day > new \DateTimeImmutable('today')) {
            return $this->problem(422, 'Stock cannot be booked for a future day.');
        }
        try {
            $movements = $this->stocktaking->post($stocktake, $day, ($body['uncountedAsZero'] ?? false) === true, $this->user());
        } catch (DocumentRuleException $e) {
            return $this->rule($e);
        }

        return new JsonResponse(['movements' => $movements] + $this->head($stocktake));
    }

    #[Route(path: '/v1/stocktakes/{id}', name: 'api_stocktake_discard', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function discard(string $id): Response
    {
        $stocktake = $this->stocktake($id);
        $this->assertCan($stocktake->getWorkspace(), Capability::InventoryAdjust);
        try {
            $this->stocktaking->discard($stocktake);
        } catch (DocumentRuleException $e) {
            return $this->rule($e);
        }

        return new Response(null, 204);
    }

    #[Route(path: '/v1/stocktake_lines/{id}', name: 'api_stocktake_line_count', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function count(string $id, Request $request): JsonResponse
    {
        $line = $this->find(StocktakeLine::class, $id);
        if (!$line instanceof StocktakeLine) {
            throw new NotFoundHttpException('Line not found.');
        }
        $ws = $this->workspace($line->getWorkspace());
        $this->assertCan($ws, Capability::InventoryBook);
        $body = $this->body($request);
        if (!\array_key_exists('counted', $body) || !(\is_string($body['counted']) || \is_int($body['counted']) || \is_float($body['counted']) || $body['counted'] === null)) {
            return $this->problem(422, 'Enter what you counted: zero or more, at most four decimals.');
        }
        try {
            $this->stocktaking->count($line, $body['counted'] === null ? null : (string) $body['counted'], $this->user());
        } catch (DocumentRuleException $e) {
            return $this->rule($e);
        }

        return new JsonResponse(['id' => $id, 'counted' => $line->getCounted()]);
    }

    /** @return array<string, mixed> */
    private function head(Stocktake $s): array
    {
        $counts = $this->em->getConnection()->fetchAssociative(
            'SELECT COUNT(*) AS line_count, COUNT(counted) AS counted_count FROM stocktake_lines WHERE stocktake_id = ?',
            [$s->getId()->toBinary()],
        ) ?: ['line_count' => 0, 'counted_count' => 0];

        return [
            'id' => $s->getId()->toRfc4122(),
            'warehouse' => '/v1/warehouses/'.$s->getWarehouse()->getId()->toRfc4122(),
            'warehouseName' => $s->getWarehouse()->getName(),
            'status' => $s->getStatus(),
            'note' => $s->getNote(),
            'countedOn' => $s->getCountedOn()?->format('Y-m-d'),
            'createdAt' => $s->getCreatedAt()->format(\DATE_ATOM),
            'createdBy' => $s->getCreatedBy()?->getFullName(),
            'postedAt' => $s->getPostedAt()?->format(\DATE_ATOM),
            'postedBy' => $s->getPostedBy()?->getFullName(),
            'lines' => (int) $counts['line_count'],
            'counted' => (int) $counts['counted_count'],
        ];
    }

    private function stocktake(string $id): Stocktake
    {
        $s = $this->find(Stocktake::class, $id);
        if (!$s instanceof Stocktake) {
            throw new NotFoundHttpException('Stocktake not found.');
        }
        $this->workspace($s->getWorkspace());

        return $s;
    }

    private function workspace(mixed $raw): Workspace
    {
        $ws = $raw instanceof Workspace ? $raw : $this->find(Workspace::class, $raw);
        if ($ws === null || !$this->security->isGranted(WorktidePermission::VIEW, $ws) || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Inventory)) {
            throw new NotFoundHttpException('Workspace not found.');
        }

        return $ws;
    }

    private function assertCan(Workspace $ws, Capability $capability): void
    {
        if (!$this->security->isGranted($capability->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to do this in this workspace.');
        }
    }

    private function find(string $class, mixed $raw): ?object
    {
        $id = \is_string($raw) ? basename($raw) : '';

        return Uuid::isValid($id) ? $this->em->find($class, Uuid::fromString($id)) : null;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function text(mixed $raw, int $max): ?string
    {
        $t = \is_string($raw) ? trim($raw) : '';

        return $t === '' ? null : mb_substr($t, 0, $max);
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    private function rule(DocumentRuleException $e): JsonResponse
    {
        return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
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
