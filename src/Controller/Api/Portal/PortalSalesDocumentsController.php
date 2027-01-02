<?php

declare(strict_types=1);

namespace App\Controller\Api\Portal;

use App\Entity\BusinessDocument;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Erp\Pdf\PdfUnavailableException;
use App\Erp\Sales\ArchivedPdfTamperedException;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Repository\WorkspaceModuleRepository;
use App\Service\Portal\PortalAccessResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Customer portal "Belege": the customer's posted sales documents (quotes,
 * order confirmations, delivery notes, invoices, credit notes, cancellations)
 * with their archived PDFs.
 *
 * Only what the customer was actually issued: posted or cancelled documents of
 * their own customer record — never drafts. The PDF is the archived one, the
 * same bytes the customer received by mail. Gated by the portal feature
 * `sales_documents` and the workspace's sales module.
 */
final class PortalSalesDocumentsController
{
    private const array VISIBLE = [BusinessDocumentStatus::Posted, BusinessDocumentStatus::Cancelled];

    public function __construct(
        private readonly PortalAccessResolver $portal,
        private readonly EntityManagerInterface $em,
        private readonly WorkspaceModuleRepository $modules,
        private readonly BusinessDocumentPdf $pdf,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route(path: '/v1/portal/sales_documents', name: 'api_portal_sales_documents_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $this->assertEnabled();
        $documents = $this->em->getRepository(BusinessDocument::class)->findBy(
            // Purchase orders to a partner that is also a customer stay internal.
            ['customer' => $this->portal->customer(), 'status' => self::VISIBLE, 'type' => BusinessDocument::SALES_TYPES],
            ['documentDate' => 'DESC', 'number' => 'DESC'],
            500,
        );

        return new JsonResponse(['documents' => array_map($this->dto(...), $documents)]);
    }

    #[Route(path: '/v1/portal/sales_documents/{id}/pdf', name: 'api_portal_sales_documents_pdf', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function pdf(string $id, Request $request): Response
    {
        $this->assertEnabled();
        $document = Uuid::isValid($id) ? $this->em->find(BusinessDocument::class, Uuid::fromString($id)) : null;
        if ($document === null
            || $document->getCustomer() !== $this->portal->customer()
            || !\in_array($document->getType(), BusinessDocument::SALES_TYPES, true)
            || !\in_array($document->getStatus(), self::VISIBLE, true)) {
            throw new NotFoundHttpException('Document not found.');
        }

        try {
            $bytes = $this->pdf->pdf($document);
        } catch (PdfUnavailableException) {
            return $this->problem(503, 'portal_sales_documents.pdf_unavailable');
        } catch (ArchivedPdfTamperedException) {
            // Staff gets the details in the log; the customer only learns it is unavailable.
            $this->logger->error('Archived PDF altered, refused in the portal.', ['documentId' => $id]);

            return $this->problem(503, 'portal_sales_documents.pdf_unavailable');
        }
        $name = $document->getNumber() . '.pdf';

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(
                $request->query->getBoolean('download') ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
                $name,
                (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name),
            ),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertEnabled(): void
    {
        $this->portal->assertFeatureEnabled('sales_documents');
        if (!\in_array(WorkspaceModuleCode::Sales, $this->modules->enabledCodes($this->portal->workspace()), true)) {
            throw new NotFoundHttpException();
        }
    }

    /** @return array<string, mixed> */
    private function dto(BusinessDocument $d): array
    {
        $type = $d->getType()->value;
        $prepaid = $d->getPrepaidAt();

        return [
            'id' => $d->getId()->toRfc4122(),
            'type' => $type,
            'typeLabel' => $this->translator->trans('type.' . $type, [], 'documents'),
            'number' => $d->getNumber(),
            'documentDate' => $d->getDocumentDate()->format('Y-m-d'),
            // Due date only where the customer has to act on it.
            'dueDate' => $type === 'invoice' && $prepaid === null ? $d->getDueDate()?->format('Y-m-d') : null,
            'prepaidAt' => $prepaid?->format('Y-m-d'),
            'grossMinor' => $d->getGrossMinor(),
            'currency' => $d->getCurrency(),
            'cancelled' => $d->getStatus() === BusinessDocumentStatus::Cancelled,
            'corrects' => $d->getCorrects()?->getNumber(),
            'subject' => $d->getSubject(),
        ];
    }

    private function problem(int $status, string $key): JsonResponse
    {
        return new JsonResponse(['title' => 'An error occurred', 'status' => $status, 'detail' => $this->translator->trans($key)], $status);
    }
}
