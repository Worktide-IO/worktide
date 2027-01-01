<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BankStatement;
use App\Entity\BankTransaction;
use App\Entity\BusinessDocument;
use App\Entity\Customer;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Banking\BankMatcher;
use App\Erp\Banking\BankStatementImporter;
use App\Erp\Banking\BankTransactionBooker;
use App\Erp\Banking\NotACamtFileException;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bank statement import and matching (erp-plan 2.6, E4b). Statements and
 * transactions are read as plain resources; this controller imports,
 * suggests, books and sets aside.
 *
 * POST   /v1/bank_statements/import              multipart: file, workspace
 * DELETE /v1/bank_statements/{id}                only while nothing of it is booked
 * GET    /v1/bank_transaction_suggestions?workspace=…[&statement=…]
 *        open transactions with what they probably settle
 * POST   /v1/bank_transactions/{id}/book         {customer?, allocations: [{document, amountMinor}], note?}
 * POST   /v1/bank_transactions/{id}/ignore       {ignored: bool}
 */
final class BankStatementsController
{
    private const string REQ = '[0-9a-f-]{36}';
    private const int MAX_UPLOAD = 20_000_000;
    private const int MAX_SUGGESTIONS = 500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly BankStatementImporter $importer,
        private readonly BankMatcher $matcher,
        private readonly BankTransactionBooker $booker,
        private readonly TranslatorInterface $translator,
    ) {}

    /** 201 new, 200 when exactly this file was imported before. */
    #[Route(path: '/v1/bank_statements/import', name: 'api_bank_statement_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $user = $this->user();
        $ws = $this->workspace($request->request->get('workspace'));
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->problem(422, 'Choose a file.');
        }
        if ($file->getSize() > self::MAX_UPLOAD) {
            return $this->problem(422, 'The file is too large.');
        }
        try {
            $result = $this->importer->import($ws, (string) file_get_contents($file->getPathname()), $file->getClientOriginalName(), $user);
        } catch (NotACamtFileException $e) {
            return $this->problem(422, $e->getMessage());
        }

        return new JsonResponse([
            'created' => $result['created'],
            'imported' => $result['imported'],
            'duplicates' => $result['duplicates'],
            'statements' => array_map(static fn (BankStatement $s) => [
                '@id' => '/v1/bank_statements/' . $s->getId()->toRfc4122(),
                'id' => $s->getId()->toRfc4122(),
                'format' => $s->getFormat(),
                'accountIban' => $s->getAccountIban(),
                'fromDate' => $s->getFromDate()?->format('Y-m-d'),
                'toDate' => $s->getToDate()?->format('Y-m-d'),
                'transactionCount' => $s->getTransactionCount(),
                'duplicateCount' => $s->getDuplicateCount(),
            ], $result['statements']),
        ], $result['created'] ? 201 : 200);
    }

    #[Route(path: '/v1/bank_statements/{id}', name: 'api_bank_statement_delete', requirements: ['id' => self::REQ], methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $user = $this->user();
        $statement = $this->find(BankStatement::class, $id) ?? throw new NotFoundHttpException('Statement not found.');
        $this->assertAllowed($statement->getWorkspace());
        try {
            $this->booker->deleteStatement($statement, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem(409, $e->getMessage());
        }

        return new Response(null, 204);
    }

    #[Route(path: '/v1/bank_transaction_suggestions', name: 'api_bank_transaction_suggestions', methods: ['GET'])]
    public function suggestions(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));
        $qb = $this->em->createQueryBuilder()
            ->select('t')->from(BankTransaction::class, 't')
            ->where('t.workspace = :ws AND t.payment IS NULL AND t.ignored = false')
            ->setParameter('ws', $ws)
            ->orderBy('t.bookingDate', 'DESC')->addOrderBy('t.createdAt', 'DESC')
            ->setMaxResults(self::MAX_SUGGESTIONS);
        $statementId = $request->query->get('statement');
        if (\is_string($statementId) && $statementId !== '') {
            $statement = $this->find(BankStatement::class, $statementId);
            if ($statement === null || $statement->getWorkspace() !== $ws) {
                throw new NotFoundHttpException('Statement not found.');
            }
            $qb->andWhere('t.statement = :s')->setParameter('s', $statement);
        }
        /** @var list<BankTransaction> $transactions */
        $transactions = $qb->getQuery()->getResult();
        $suggestions = $this->matcher->suggest($ws, $transactions);

        return new JsonResponse([
            'items' => array_map(static fn (BankTransaction $t) => [
                'transaction' => self::transaction($t),
                'suggestion' => $suggestions[$t->getId()->toRfc4122()] ?? null,
            ], $transactions),
        ]);
    }

    #[Route(path: '/v1/bank_transactions/{id}/book', name: 'api_bank_transaction_book', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function book(string $id, Request $request): JsonResponse
    {
        $user = $this->user();
        $t = $this->find(BankTransaction::class, $id) ?? throw new NotFoundHttpException('Transaction not found.');
        $ws = $t->getWorkspace();
        $this->assertAllowed($ws);
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'Send a JSON body.');
        }
        $customer = null;
        if (($body['customer'] ?? null) !== null) {
            $customer = $this->find(Customer::class, $body['customer']);
            if ($customer === null || $customer->getWorkspace() !== $ws) {
                return $this->problem(422, 'This customer belongs to another workspace.');
            }
        }
        $raw = $body['allocations'] ?? [];
        if (!\is_array($raw) || !array_is_list($raw)) {
            return $this->problem(422, 'Choose at least one invoice or credit note.');
        }
        $allocations = [];
        foreach ($raw as $row) {
            $doc = \is_array($row) ? $this->find(BusinessDocument::class, $row['document'] ?? null) : null;
            if ($doc === null || $doc->getWorkspace() !== $ws) {
                return $this->problem(422, 'This document does not exist.');
            }
            if (!\is_int($row['amountMinor'] ?? null)) {
                return $this->problem(422, 'Enter the amount for {{ number }}.', ['{{ number }}' => (string) $doc->getNumber()]);
            }
            $allocations[] = [$doc, $row['amountMinor']];
        }
        $note = \is_string($body['note'] ?? null) && trim($body['note']) !== '' ? mb_substr(trim($body['note']), 0, 5000) : null;

        try {
            $payment = $this->booker->book($t, $customer, $allocations, $note, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse([
            'transaction' => '/v1/bank_transactions/' . $t->getId()->toRfc4122(),
            'payment' => '/v1/payments/' . $payment->getId()->toRfc4122(),
            'state' => $t->getState(),
            'unallocatedMinor' => $payment->getUnallocatedMinor(),
        ], 201);
    }

    #[Route(path: '/v1/bank_transactions/{id}/ignore', name: 'api_bank_transaction_ignore', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function ignore(string $id, Request $request): JsonResponse
    {
        $this->user();
        $t = $this->find(BankTransaction::class, $id) ?? throw new NotFoundHttpException('Transaction not found.');
        $this->assertAllowed($t->getWorkspace());
        try {
            $ignored = $request->toArray()['ignored'] ?? true;
        } catch (\Throwable) {
            $ignored = true;
        }
        try {
            $this->booker->ignore($t, (bool) $ignored);
        } catch (DocumentRuleException $e) {
            return $this->problem(409, $e->getMessage());
        }

        return new JsonResponse(['transaction' => '/v1/bank_transactions/' . $t->getId()->toRfc4122(), 'state' => $t->getState()]);
    }

    /** @return array<string, mixed> */
    private static function transaction(BankTransaction $t): array
    {
        return [
            '@id' => '/v1/bank_transactions/' . $t->getId()->toRfc4122(),
            'id' => $t->getId()->toRfc4122(),
            'statement' => '/v1/bank_statements/' . $t->getStatement()->getId()->toRfc4122(),
            'bookingDate' => $t->getBookingDate()->format('Y-m-d'),
            'valueDate' => $t->getValueDate()?->format('Y-m-d'),
            'amountMinor' => $t->getAmountMinor(),
            'currency' => $t->getCurrency(),
            'counterpartyName' => $t->getCounterpartyName(),
            'counterpartyIban' => $t->getCounterpartyIban(),
            'remittance' => $t->getRemittance(),
            'reference' => $t->getReference(),
            'endToEndId' => $t->getEndToEndId(),
            'state' => $t->getState(),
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
