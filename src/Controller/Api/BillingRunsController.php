<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BillingRun;
use App\Entity\BusinessDocument;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Billing\BillingPlanner;
use App\Erp\Billing\BillingRunExecutor;
use App\Erp\Billing\CustomerBill;
use App\Erp\Billing\PlannedLine;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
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
 * Billing runs (erp-plan 2.8): preview, run, roll back. Listing and reading
 * runs is the plain BillingRun resource.
 *
 * Body of preview and run: workspace, from, to (Y-m-d, at most one year),
 * roundingMinutes (0, 5, 6, 10, 15, 30), detail (grouped | entries) and
 * customers (ids; optional for the preview, required for the run).
 */
final class BillingRunsController
{
    private const string REQ = '[0-9a-f-]{36}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly BillingPlanner $planner,
        private readonly BillingRunExecutor $executor,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/billing_runs/preview', name: 'api_billing_run_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $input = $this->input($request, customersRequired: false);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        [$ws, $from, $to, $rounding, $detail, $customers] = $input;
        $plan = $this->planner->plan($ws, $from, $to, $rounding, $detail, $customers);

        return new JsonResponse([
            'customers' => array_map(self::bill(...), $plan['bills']),
            'unassigned' => ['count' => $plan['unassignedCount'], 'minutes' => $plan['unassignedMinutes']],
        ]);
    }

    #[Route(path: '/v1/billing_runs', name: 'api_billing_run_execute', methods: ['POST'])]
    public function execute(Request $request): JsonResponse
    {
        $input = $this->input($request, customersRequired: true);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        [$ws, $from, $to, $rounding, $detail, $customers] = $input;
        \assert($customers !== null);

        try {
            $result = $this->executor->execute($ws, $from, $to, $rounding, $detail, $customers, $this->user());
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage());
        }
        $run = $result['run'];
        $id = $run->getId()->toRfc4122();

        return new JsonResponse([
            '@id' => '/v1/billing_runs/' . $id,
            'id' => $id,
            'documents' => array_map(static fn (BusinessDocument $d) => [
                '@id' => '/v1/business_documents/' . $d->getId()->toRfc4122(),
                'id' => $d->getId()->toRfc4122(),
                'customerName' => $d->getCustomer()?->getName(),
                'netMinor' => $d->getNetMinor(),
                'currency' => $d->getCurrency(),
            ], $result['documents']),
        ], 201);
    }

    #[Route(path: '/v1/billing_runs/{id}/rollback', name: 'api_billing_run_rollback', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function rollback(string $id): JsonResponse
    {
        $run = Uuid::isValid($id) ? $this->em->find(BillingRun::class, Uuid::fromString($id)) : null;
        if ($run === null) {
            throw new NotFoundHttpException('Billing run not found.');
        }
        $this->assertAllowed($run->getWorkspace());

        try {
            $result = $this->executor->rollback($run, $this->user());
        } catch (DocumentRuleException $e) {
            return $this->problem(409, $e->getMessage());
        }

        return new JsonResponse($result);
    }

    /**
     * @return JsonResponse|array{0: Workspace, 1: \DateTimeImmutable, 2: \DateTimeImmutable, 3: int, 4: string, 5: list<string>|null}
     */
    private function input(Request $request, bool $customersRequired): JsonResponse|array
    {
        $this->user();
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'Send a JSON body.');
        }
        $wsId = basename((string) ($body['workspace'] ?? ''));
        $ws = Uuid::isValid($wsId) ? $this->em->find(Workspace::class, Uuid::fromString($wsId)) : null;
        if ($ws === null) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        $this->assertAllowed($ws);

        $from = self::date($body['from'] ?? null);
        $to = self::date($body['to'] ?? null);
        if ($from === null || $to === null || $from > $to) {
            return $this->problem(422, 'Choose a period: from and to as dates, from not after to.');
        }
        if ($from->modify('+1 year') <= $to) {
            return $this->problem(422, 'A billing run covers at most one year.');
        }
        $rounding = $body['roundingMinutes'] ?? 0;
        if (!\is_int($rounding) || !\in_array($rounding, BillingPlanner::ROUNDING, true)) {
            return $this->problem(422, 'Round to 0, 5, 6, 10, 15 or 30 minutes.');
        }
        $detail = $body['detail'] ?? BillingPlanner::DETAIL_GROUPED;
        if (!\in_array($detail, [BillingPlanner::DETAIL_GROUPED, BillingPlanner::DETAIL_ENTRIES], true)) {
            return $this->problem(422, 'Choose grouped or entries as the level of detail.');
        }
        $customers = null;
        if (\array_key_exists('customers', $body) && $body['customers'] !== null) {
            if (!\is_array($body['customers'])) {
                return $this->problem(422, 'Choose at least one customer.');
            }
            $customers = array_values(array_unique(array_map(static fn ($c) => basename((string) $c), $body['customers'])));
        }
        if ($customersRequired && ($customers === null || $customers === [])) {
            return $this->problem(422, 'Choose at least one customer.');
        }

        return [$ws, $from, $to, $rounding, $detail, $customers];
    }

    private function assertAllowed(Workspace $ws): void
    {
        if (!$this->security->isGranted(WorktidePermission::VIEW, $ws) || !$this->modules->isEnabled($ws, WorkspaceModuleCode::BillingServices)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        if (!$this->security->isGranted(Capability::BillingRunExecute->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to run billing in this workspace.');
        }
    }

    private static function date(mixed $raw): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        return $d !== false && $d->format('Y-m-d') === $raw ? $d : null;
    }

    /** @return array<string, mixed> */
    private static function bill(CustomerBill $b): array
    {
        return [
            'customer' => ['@id' => '/v1/customers/' . $b->customer->getId()->toRfc4122(), 'id' => $b->customer->getId()->toRfc4122(), 'name' => $b->customer->getName()],
            'currency' => $b->currency,
            'billable' => $b->isBillable(),
            'taxCode' => $b->taxCode === null ? null : ['id' => $b->taxCode->getId()->toRfc4122(), 'code' => $b->taxCode->getCode(), 'name' => $b->taxCode->getName()],
            'netMinor' => $b->netMinor(),
            'minutes' => $b->minutes(),
            'timeEntryCount' => $b->timeEntryCount(),
            'warnings' => array_map(static fn (string $code, array $w) => ['code' => $code] + $w, array_keys($b->warnings), $b->warnings),
            'lines' => array_map(static fn (PlannedLine $l) => [
                'kind' => $l->kind,
                'name' => $l->name,
                'description' => $l->description,
                'quantity' => $l->quantity,
                'unit' => $l->unit,
                'unitPriceMinor' => $l->unitPriceMinor,
                'netMinor' => $l->netMinor,
                'minutes' => $l->minutes,
                'timeEntryCount' => \count($l->timeEntries),
                'periodStart' => $l->periodStart?->format('Y-m-d'),
                'periodEnd' => $l->periodEnd?->format('Y-m-d'),
            ], [...$b->timeLines, ...$b->subscriptionLines]),
        ];
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    private function problem(int $status, string $template): JsonResponse
    {
        return new JsonResponse([
            '@type' => 'Error',
            'title' => 'An error occurred',
            'status' => $status,
            'detail' => $this->translator->trans($template, [], 'validators'),
        ], $status);
    }
}
