<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\AccountingExport;
use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Accounting\Datev\DatevExporter;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Hand-over to accounting (erp-plan 2.6, E4d). Exports are read as a plain
 * resource; this controller previews, creates, downloads and deletes them.
 *
 * GET    /v1/accounting_export_preview?workspace=…&from=…&to=…
 * POST   /v1/accounting_exports                {workspace, from, to}
 * GET    /v1/accounting_exports/{id}/download  the ZIP
 * DELETE /v1/accounting_exports/{id}           releases what it marked
 */
final class AccountingExportsController
{
    private const string REQ = '[0-9a-f-]{36}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ModuleRegistry $modules,
        private readonly DatevExporter $datev,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'file_storage.filesystem')]
        private readonly FilesystemOperator $storage,
    ) {}

    #[Route(path: '/v1/accounting_export_preview', name: 'api_accounting_export_preview', methods: ['GET'])]
    public function preview(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));
        [$from, $to] = $this->period($request->query->get('from'), $request->query->get('to'));
        if ($from === null || $to === null) {
            return $this->problem(422, 'Enter the period as from and to dates.');
        }
        $plan = $this->datev->plan($ws, $from, $to);

        return new JsonResponse([
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'documents' => \count($plan->documents) + \count($plan->reversals) + \count($plan->settled),
            'payments' => \count($plan->payments),
            'rows' => \count($plan->bookings),
            'problems' => $this->messages($plan->problems),
            'notes' => $this->messages($plan->notes),
            'ready' => $plan->problems === [] && !$plan->isEmpty(),
        ]);
    }

    #[Route(path: '/v1/accounting_exports', name: 'api_accounting_export_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->user();
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'The request body is not valid JSON.');
        }
        $ws = $this->workspace($body['workspace'] ?? null);
        [$from, $to] = $this->period($body['from'] ?? null, $body['to'] ?? null);
        if ($from === null || $to === null) {
            return $this->problem(422, 'Enter the period as from and to dates.');
        }
        try {
            $export = $this->datev->export($ws, $from, $to, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse(self::export($export), 201);
    }

    #[Route(path: '/v1/accounting_exports/{id}/download', name: 'api_accounting_export_download', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function download(string $id): Response
    {
        $export = $this->find($id);
        $bytes = $this->storage->read($export->getFilePath());
        if (!hash_equals($export->getFileSha256(), hash('sha256', $bytes))) {
            return $this->problem(409, 'The stored export file does not match its checksum.');
        }
        $response = new Response($bytes, 200, ['Content-Type' => 'application/zip']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $export->getFileName()));

        return $response;
    }

    #[Route(path: '/v1/accounting_exports/{id}', name: 'api_accounting_export_delete', requirements: ['id' => self::REQ], methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $user = $this->user();
        try {
            $this->datev->delete($this->find($id), $user);
        } catch (DocumentRuleException $e) {
            return $this->problem(409, $e->getMessage(), $e->parameters);
        }

        return new Response(null, 204);
    }

    /** @return array<string, mixed> */
    private static function export(AccountingExport $e): array
    {
        return [
            '@id' => '/v1/accounting_exports/' . $e->getId()->toRfc4122(),
            'id' => $e->getId()->toRfc4122(),
            'format' => $e->getFormat(),
            'periodFrom' => $e->getPeriodFrom()->format('Y-m-d'),
            'periodTo' => $e->getPeriodTo()->format('Y-m-d'),
            'documentCount' => $e->getDocumentCount(),
            'paymentCount' => $e->getPaymentCount(),
            'rowCount' => $e->getRowCount(),
            'fileName' => $e->getFileName(),
        ];
    }

    /**
     * @param list<array{message: string, parameters: array<string, string>}> $list
     *
     * @return list<string>
     */
    private function messages(array $list): array
    {
        return array_map(fn (array $m) => $this->translator->trans($m['message'], $m['parameters'], 'validators'), $list);
    }

    /** @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} */
    private function period(mixed $from, mixed $to): array
    {
        $parse = static function (mixed $v): ?\DateTimeImmutable {
            if (!\is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1) {
                return null;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

            return $d !== false && $d->format('Y-m-d') === $v ? $d : null;
        };

        return [$parse($from), $parse($to)];
    }

    private function find(string $id): AccountingExport
    {
        $export = Uuid::isValid($id) ? $this->em->find(AccountingExport::class, Uuid::fromString($id)) : null;
        if ($export === null) {
            throw new NotFoundHttpException('Export not found.');
        }
        $this->assertAllowed($export->getWorkspace());

        return $export;
    }

    private function workspace(mixed $raw): Workspace
    {
        $id = \is_string($raw) ? basename($raw) : '';
        $ws = Uuid::isValid($id) ? $this->em->find(Workspace::class, Uuid::fromString($id)) : null;
        if ($ws === null) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        $this->assertAllowed($ws);

        return $ws;
    }

    private function assertAllowed(Workspace $ws): void
    {
        if (!$this->security->isGranted(WorktidePermission::VIEW, $ws) || !$this->modules->isEnabled($ws, WorkspaceModuleCode::AccountingExport)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        if (!$this->security->isGranted(Capability::AccountingExport->value, $ws)) {
            throw new AccessDeniedHttpException('You are not allowed to export to accounting in this workspace.');
        }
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
