<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BusinessDocument;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Inventory\StockLedger;
use App\Erp\Purchasing\ReorderProposal;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bestellvorschlag (E6c, modules purchasing + inventory, purchasing.create):
 *
 *   GET  /v1/reorder_proposal?workspace=…   articles below their reorder point, grouped by supplier
 *   POST /v1/reorder_proposal/orders        {"workspace", "lines": [{"product", "quantity"}]}
 *                                           → one purchase order draft per supplier
 */
final class ReorderProposalController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly ReorderProposal $proposal,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/reorder_proposal', name: 'api_reorder_proposal', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));

        /** @var array<string, array{supplier: array<string, string>|null, lines: list<array<string, mixed>>}> $groups */
        $groups = [];
        foreach ($this->proposal->proposals($ws) as $r) {
            $sp = $r['supplierProduct'];
            $supplier = $sp?->getSupplier();
            $key = $supplier?->getId()->toRfc4122() ?? '';
            $groups[$key] ??= [
                'supplier' => $supplier === null ? null : [
                    '@id' => '/v1/customers/' . $supplier->getId()->toRfc4122(),
                    'id' => $supplier->getId()->toRfc4122(),
                    'name' => $supplier->getName(),
                ],
                'lines' => [],
            ];
            $p = $r['product'];
            $price = $sp?->getPurchasePriceNet();
            $groups[$key]['lines'][] = [
                'product' => '/v1/products/' . $p->getId()->toRfc4122(),
                'id' => $p->getId()->toRfc4122(),
                'name' => $p->getName(),
                'sku' => $p->getSku(),
                'unit' => $p->getUnit(),
                'total' => StockLedger::format($r['total']),
                'reserved' => StockLedger::format($r['reserved']),
                'available' => StockLedger::format($r['available']),
                'onOrder' => StockLedger::format($r['onOrder']),
                'reorderPoint' => $p->getReorderPoint(),
                'reorderQuantity' => $p->getReorderQuantity(),
                'quantity' => StockLedger::format($r['quantity']),
                'supplierProduct' => $sp === null ? null : [
                    'supplierSku' => $sp->getSupplierSku(),
                    'purchasePriceNet' => $price,
                    'currency' => $sp->getCurrency(),
                    'minOrderQuantity' => $sp->getMinOrderQuantity(),
                    'packSize' => $sp->getPackSize(),
                    'leadTimeDays' => $sp->getLeadTimeDays(),
                ],
            ];
        }
        // Suppliers by name; articles without one last.
        uasort($groups, static fn (array $a, array $b) => [$a['supplier'] === null, $a['supplier']['name'] ?? ''] <=> [$b['supplier'] === null, $b['supplier']['name'] ?? '']);

        return new JsonResponse(['groups' => array_values($groups)]);
    }

    #[Route(path: '/v1/reorder_proposal/orders', name: 'api_reorder_proposal_orders', methods: ['POST'])]
    public function orders(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent() ?: '{}', true);
        $body = \is_array($body) ? $body : [];
        $ws = $this->workspace($body['workspace'] ?? null);

        $lines = [];
        $seen = [];
        foreach (\is_array($body['lines'] ?? null) ? $body['lines'] : [] as $raw) {
            $id = \is_array($raw) && \is_string($raw['product'] ?? null) ? basename($raw['product']) : '';
            $product = Uuid::isValid($id) ? $this->em->find(Product::class, Uuid::fromString($id)) : null;
            if ($product === null || $product->getWorkspace() !== $ws || $product->getDeletedAt() !== null) {
                return $this->problem(422, 'Choose articles of this workspace.');
            }
            if (isset($seen[$id])) {
                return $this->problem(422, 'Each article only once.');
            }
            $seen[$id] = true;
            $q = \is_string($raw['quantity'] ?? null) ? str_replace(',', '.', trim($raw['quantity'])) : '';
            if (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $q) !== 1 || !BigDecimal::of($q)->isPositive()) {
                return $this->problem(422, 'Enter a quantity above zero for "{article}".', ['{article}' => $product->getName()]);
            }
            $lines[] = ['product' => $product, 'quantity' => BigDecimal::of($q)];
        }
        if ($lines === []) {
            return $this->problem(422, 'Choose at least one article.');
        }

        try {
            $orders = $this->proposal->createOrders($ws, $lines);
        } catch (DocumentRuleException $e) {
            return $this->problem(422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(['orders' => array_map(static fn (BusinessDocument $d) => [
            '@id' => '/v1/business_documents/' . $d->getId()->toRfc4122(),
            'id' => $d->getId()->toRfc4122(),
            'supplierName' => $d->getCustomer()?->getName(),
            'lineCount' => $d->getLines()->count(),
        ], $orders)], 201);
    }

    private function workspace(mixed $raw): Workspace
    {
        if (!$this->security->getUser() instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $id = \is_string($raw) ? basename($raw) : '';
        $ws = Uuid::isValid($id) ? $this->em->find(Workspace::class, Uuid::fromString($id)) : null;
        if ($ws === null
            || !$this->security->isGranted(WorktidePermission::VIEW, $ws)
            || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Purchasing)
            || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Inventory)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        if (!$this->security->isGranted(Capability::PurchasingCreate->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to create purchase orders in this workspace.');
        }

        return $ws;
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
