<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Enum\Capability;
use App\Entity\Enum\IncomingInvoiceStatus;
use App\Entity\InboundEvent;
use App\Entity\IncomingInvoice;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\EInvoice\IncomingInvoiceImporter;
use App\Erp\EInvoice\NotAnEInvoiceException;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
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
 * Incoming e-invoices beyond plain CRUD: import from an upload or an inbox
 * message, the archived original, approve and reject.
 */
final class IncomingInvoicesController
{
    private const string REQ = '[0-9a-f-]{36}';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly IncomingInvoiceImporter $importer,
        #[Autowire(service: 'file_storage.filesystem')]
        private readonly FilesystemOperator $storage,
        private readonly TranslatorInterface $translator,
    ) {}

    /** Multipart: `file` and `workspace` (IRI or UUID). 201 new, 200 already imported. */
    #[Route(path: '/v1/incoming_invoices/import', name: 'api_incoming_invoice_import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $workspace = $this->workspace((string) $request->request->get('workspace', ''));
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->problem(422, 'Choose a file.');
        }
        $bytes = (string) file_get_contents($file->getPathname());

        try {
            $result = $this->importer->import($workspace, $bytes, $file->getClientOriginalName(), (string) $file->getClientMimeType());
        } catch (NotAnEInvoiceException $e) {
            return $this->problem(422, $e->getMessage());
        }
        $this->em->flush();

        return new JsonResponse(self::ref($result['invoice']), $result['created'] ? 201 : 200);
    }

    /** Import the e-invoices attached to an inbox message — for personal mailboxes, which are not imported automatically. */
    #[Route(path: '/v1/inbound_events/{id}/import_einvoices', name: 'api_inbound_event_import_einvoices', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function importFromEvent(string $id): JsonResponse
    {
        $event = Uuid::isValid($id) ? $this->em->find(InboundEvent::class, Uuid::fromString($id)) : null;
        if ($event === null || !$this->security->isGranted(WorktidePermission::VIEW, $event->getChannel())) {
            throw new NotFoundHttpException('Message not found.');
        }
        $this->assertCapture($event->getWorkspace());

        $invoices = $this->importer->importFromEvent($event);
        $this->em->flush();

        return new JsonResponse(['invoices' => array_map(self::ref(...), $invoices)]);
    }

    #[Route(path: '/v1/incoming_invoices/{id}/original', name: 'api_incoming_invoice_original', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function original(string $id): Response
    {
        $invoice = $this->invoice($id, Capability::IncomingInvoiceCapture);
        $bytes = $this->storage->read($invoice->getOriginalPath());
        if (!hash_equals($invoice->getOriginalChecksum(), hash('sha256', $bytes))) {
            return $this->problem(500, 'The archived original of this invoice was altered. Ask an administrator to restore it from a backup.');
        }
        $name = $invoice->getOriginalFilename();

        return new Response($bytes, 200, [
            // Served as a download with a fixed type: the file came from a stranger.
            'Content-Type' => str_ends_with(strtolower($name), '.pdf') || str_starts_with($bytes, '%PDF-') ? 'application/pdf' : 'application/xml',
            'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name)),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    #[Route(path: '/v1/incoming_invoices/{id}/approve', name: 'api_incoming_invoice_approve', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function approve(string $id): JsonResponse
    {
        return $this->decide($id, IncomingInvoiceStatus::Approved, null);
    }

    #[Route(path: '/v1/incoming_invoices/{id}/reject', name: 'api_incoming_invoice_reject', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function reject(string $id, Request $request): JsonResponse
    {
        $reason = trim((string) ($request->toArray()['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            return $this->problem(422, 'Give a reason for the rejection (up to 500 characters).');
        }

        return $this->decide($id, IncomingInvoiceStatus::Rejected, $reason);
    }

    private function decide(string $id, IncomingInvoiceStatus $status, ?string $reason): JsonResponse
    {
        $invoice = $this->invoice($id, Capability::IncomingInvoiceApprove);
        if ($invoice->getStatus() !== IncomingInvoiceStatus::Received) {
            return $this->problem(409, 'Only received invoices can be approved or rejected.');
        }
        $invoice->decide($status, $this->user(), $reason, new \DateTimeImmutable());
        $this->em->flush();

        return new JsonResponse(self::ref($invoice) + ['decidedAt' => $invoice->getDecidedAt()?->format(\DATE_ATOM)]);
    }

    private function invoice(string $id, Capability $capability): IncomingInvoice
    {
        $this->user();
        $invoice = Uuid::isValid($id) ? $this->em->find(IncomingInvoice::class, Uuid::fromString($id)) : null;
        if ($invoice === null
            || !$this->security->isGranted(WorktidePermission::VIEW, $invoice->getWorkspace())
            || !$this->importer->isEnabled($invoice->getWorkspace())) {
            throw new NotFoundHttpException('Invoice not found.');
        }
        if (!$this->security->isGranted($capability->value, $invoice->getWorkspace())) {
            throw new AccessDeniedHttpException('You are not allowed to do this with incoming invoices.');
        }

        return $invoice;
    }

    private function workspace(string $ref): Workspace
    {
        $this->user();
        $id = basename($ref);
        $workspace = Uuid::isValid($id) ? $this->em->find(Workspace::class, Uuid::fromString($id)) : null;
        if ($workspace === null || !$this->security->isGranted(WorktidePermission::VIEW, $workspace) || !$this->importer->isEnabled($workspace)) {
            throw new NotFoundHttpException('Workspace not found.');
        }
        $this->assertCapture($workspace);

        return $workspace;
    }

    private function assertCapture(Workspace $workspace): void
    {
        if (!$this->importer->isEnabled($workspace)) {
            throw new NotFoundHttpException();
        }
        if (!$this->security->isGranted(Capability::IncomingInvoiceCapture->value, $workspace)) {
            throw new AccessDeniedHttpException('You are not allowed to do this with incoming invoices.');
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

    /** @return array{'@id': string, id: string, status: string, documentNumber: string, sellerName: string} */
    private static function ref(IncomingInvoice $i): array
    {
        $id = $i->getId()->toRfc4122();

        return ['@id' => '/v1/incoming_invoices/' . $id, 'id' => $id, 'status' => $i->getStatus()->value, 'documentNumber' => $i->getDocumentNumber(), 'sellerName' => $i->getSellerName()];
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
