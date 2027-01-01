<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BusinessDocument;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\Capability;
use App\Entity\Enum\PaymentMethod;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Payment;
use App\Entity\PaymentAllocation;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Payments\PaymentRecorder;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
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
 * Payments and open items (erp-plan 2.6, E4). Reading payments and
 * allocations is the plain resource; everything that changes balances goes
 * through here so it runs with the documents locked (PaymentRecorder).
 *
 * POST /v1/payments
 *   {workspace, customer?, amountMinor, currency, receivedOn (Y-m-d), method,
 *    reference?, payerName?, note?, allocations?: [{document, amountMinor}]}
 * POST   /v1/payments/{id}/allocations   {allocations: [...]}
 * DELETE /v1/payments/{id}
 * DELETE /v1/payment_allocations/{id}
 * GET    /v1/open_items/summary?workspace=…   totals, ageing, per customer
 */
final class PaymentsController
{
    private const string REQ = '[0-9a-f-]{36}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly PaymentRecorder $recorder,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/payments', name: 'api_payment_record', methods: ['POST'])]
    public function record(Request $request): JsonResponse
    {
        $user = $this->user();
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $ws = $this->workspace($body['workspace'] ?? null);

        $customer = null;
        if (($body['customer'] ?? null) !== null) {
            $customer = $this->find(Customer::class, $body['customer']);
            if ($customer === null || $customer->getWorkspace() !== $ws) {
                return $this->problem(422, 'This customer belongs to another workspace.');
            }
        }
        $amount = $body['amountMinor'] ?? null;
        if (!\is_int($amount) || abs($amount) > 100_000_000_000) {
            return $this->problem(422, 'Enter the amount of the payment.');
        }
        $currency = $body['currency'] ?? null;
        if (!\is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return $this->problem(422, 'Enter the currency as a three-letter code.');
        }
        $receivedOn = self::date($body['receivedOn'] ?? null);
        if ($receivedOn === null) {
            return $this->problem(422, 'Enter the day the payment was received.');
        }
        $method = \is_string($body['method'] ?? null) ? PaymentMethod::tryFrom($body['method']) : null;
        if ($method === null) {
            return $this->problem(422, 'Choose how it was paid.');
        }
        $allocations = $this->allocations($ws, $body['allocations'] ?? []);
        if ($allocations instanceof JsonResponse) {
            return $allocations;
        }

        try {
            $payment = $this->recorder->record(
                $ws,
                $customer,
                $amount,
                $currency,
                $receivedOn,
                $method,
                self::text($body['reference'] ?? null, 500),
                self::text($body['payerName'] ?? null, 160),
                self::text($body['note'] ?? null, 5000),
                $allocations,
                $user,
            );
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(self::payment($payment), 201);
    }

    #[Route(path: '/v1/payments/{id}/allocations', name: 'api_payment_allocate', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function allocate(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $payment = $this->find(Payment::class, $id) ?? throw new NotFoundHttpException('Payment not found.');
        $this->assertAllowed($payment->getWorkspace());
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        $allocations = $this->allocations($payment->getWorkspace(), $body['allocations'] ?? []);
        if ($allocations instanceof JsonResponse) {
            return $allocations;
        }
        try {
            $this->recorder->allocate($payment, $allocations, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(self::payment($payment));
    }

    #[Route(path: '/v1/payments/{id}', name: 'api_payment_delete', requirements: ['id' => self::REQ], methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $user = $this->user();
        $payment = $this->find(Payment::class, $id) ?? throw new NotFoundHttpException('Payment not found.');
        $this->assertAllowed($payment->getWorkspace());
        try {
            $this->recorder->delete($payment, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new Response(null, 204);
    }

    #[Route(path: '/v1/payment_allocations/{id}', name: 'api_payment_unallocate', requirements: ['id' => self::REQ], methods: ['DELETE'])]
    public function unallocate(string $id): Response
    {
        $user = $this->user();
        $allocation = $this->find(PaymentAllocation::class, $id) ?? throw new NotFoundHttpException('Allocation not found.');
        $this->assertAllowed($allocation->getWorkspace());
        try {
            $this->recorder->unallocate($allocation, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new Response(null, 204);
    }

    #[Route(path: '/v1/open_items/summary', name: 'api_open_items_summary', methods: ['GET'])]
    public function summary(Request $request): JsonResponse
    {
        $this->user();
        $ws = $this->workspace($request->query->get('workspace'));
        $today = new \DateTimeImmutable('today');

        /** @var list<BusinessDocument> $docs */
        $docs = $this->em->createQuery(
            'SELECT d, c FROM ' . BusinessDocument::class . ' d LEFT JOIN d.customer c
             WHERE d.workspace = :ws AND d.status = :posted AND d.openMinor IS NOT NULL AND d.openMinor <> 0',
        )->setParameters(['ws' => $ws, 'posted' => BusinessDocumentStatus::Posted])->getResult();

        $currencies = [];
        $customers = [];
        foreach ($docs as $d) {
            $cur = (string) $d->getCurrency();
            $open = (int) $d->getOpenMinor();
            $daysOverdue = $d->getDueDate() !== null && $d->getDueDate() < $today ? (int) $d->getDueDate()->diff($today)->days : 0;
            $bucket = match (true) {
                $open < 0, $daysOverdue === 0 => 'notDue',
                $daysOverdue <= 30 => 'days1to30',
                $daysOverdue <= 60 => 'days31to60',
                $daysOverdue <= 90 => 'days61to90',
                default => 'over90',
            };
            $currencies[$cur] ??= ['currency' => $cur, 'openMinor' => 0, 'overdueMinor' => 0, 'count' => 0,
                'buckets' => ['notDue' => 0, 'days1to30' => 0, 'days31to60' => 0, 'days61to90' => 0, 'over90' => 0]];
            $currencies[$cur]['openMinor'] += $open;
            $currencies[$cur]['buckets'][$bucket] += $open;
            ++$currencies[$cur]['count'];

            $customer = $d->getCustomer();
            $key = ($customer?->getId()->toRfc4122() ?? '-') . '|' . $cur;
            $customers[$key] ??= [
                'customer' => $customer === null ? null : ['id' => $customer->getId()->toRfc4122(), 'name' => $customer->getName()],
                'currency' => $cur, 'openMinor' => 0, 'overdueMinor' => 0, 'count' => 0, 'oldestDueDate' => null,
            ];
            $customers[$key]['openMinor'] += $open;
            ++$customers[$key]['count'];
            if ($bucket !== 'notDue') {
                $currencies[$cur]['overdueMinor'] += $open;
                $customers[$key]['overdueMinor'] += $open;
                $due = $d->getDueDate()?->format('Y-m-d');
                if ($customers[$key]['oldestDueDate'] === null || $due < $customers[$key]['oldestDueDate']) {
                    $customers[$key]['oldestDueDate'] = $due;
                }
            }
        }
        $customers = array_values($customers);
        usort($customers, static fn (array $a, array $b) => [$b['overdueMinor'], $b['openMinor']] <=> [$a['overdueMinor'], $a['openMinor']]);

        $unallocated = $this->em->createQuery(
            'SELECT p.currency AS currency, SUM(p.amountMinor - p.allocatedMinor) AS amountMinor, COUNT(p.id) AS count FROM ' . Payment::class . ' p
             WHERE p.workspace = :ws AND p.amountMinor <> p.allocatedMinor GROUP BY p.currency ORDER BY p.currency',
        )->setParameter('ws', $ws)->getArrayResult();

        ksort($currencies);

        return new JsonResponse([
            'asOf' => $today->format('Y-m-d'),
            'currencies' => array_values($currencies),
            'customers' => $customers,
            'unallocated' => array_map(static fn (array $r) => ['currency' => $r['currency'], 'amountMinor' => (int) $r['amountMinor'], 'count' => (int) $r['count']], $unallocated),
        ]);
    }

    /**
     * @return JsonResponse|list<array{0: BusinessDocument, 1: int}>
     */
    private function allocations(Workspace $ws, mixed $raw): JsonResponse|array
    {
        if (!\is_array($raw) || !array_is_list($raw)) {
            return $this->problem(422, 'Choose at least one invoice or credit note.');
        }
        $out = [];
        foreach ($raw as $row) {
            $doc = \is_array($row) ? $this->find(BusinessDocument::class, $row['document'] ?? null) : null;
            // A document of another workspace looks exactly like a missing one.
            if ($doc === null || $doc->getWorkspace() !== $ws) {
                return $this->problem(422, 'This document does not exist.');
            }
            $amount = $row['amountMinor'] ?? null;
            if (!\is_int($amount)) {
                return $this->problem(422, 'Enter the amount for {{ number }}.', ['{{ number }}' => (string) $doc->getNumber()]);
            }
            $out[] = [$doc, $amount];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function payment(Payment $p): array
    {
        return [
            '@id' => '/v1/payments/' . $p->getId()->toRfc4122(),
            'id' => $p->getId()->toRfc4122(),
            'amountMinor' => $p->getAmountMinor(),
            'allocatedMinor' => $p->getAllocatedMinor(),
            'unallocatedMinor' => $p->getUnallocatedMinor(),
            'currency' => $p->getCurrency(),
            'receivedOn' => $p->getReceivedOn()->format('Y-m-d'),
            'method' => $p->getMethod()->value,
            'customerName' => $p->getCustomerName(),
            'allocations' => array_values(array_map(static fn (PaymentAllocation $a) => [
                'id' => $a->getId()?->toRfc4122(),
                'document' => '/v1/business_documents/' . $a->getDocument()->getId()->toRfc4122(),
                'documentNumber' => $a->getDocument()->getNumber(),
                'amountMinor' => $a->getAmountMinor(),
                'documentOpenMinor' => $a->getDocument()->getOpenMinor(),
            ], $p->getAllocations()->toArray())),
        ];
    }

    private function workspace(mixed $raw): Workspace
    {
        $ws = $this->find(Workspace::class, $raw) ?? throw new NotFoundHttpException('Workspace not found.');
        $this->assertAllowed($ws);

        return $ws;
    }

    private function assertAllowed(Workspace $ws): void
    {
        if (!$this->security->isGranted(WorktidePermission::VIEW, $ws) || !$this->modules->isEnabled($ws, WorkspaceModuleCode::Payments)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        if (!$this->security->isGranted(Capability::PaymentManage->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to manage payments in this workspace.');
        }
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

    private static function date(mixed $raw): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        return $d !== false && $d->format('Y-m-d') === $raw ? $d : null;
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
