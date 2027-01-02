<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\BusinessDocument;
use App\Entity\Channel;
use App\Entity\CompanyProfile;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Erp\Sales\BusinessDocumentCanceller;
use App\Erp\Pdf\PdfUnavailableException;
use App\Erp\Sales\ArchivedPdfTamperedException;
use App\Erp\Sales\BusinessDocumentConverter;
use App\Erp\Sales\BusinessDocumentMailer;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Erp\Sales\BusinessDocumentPoster;
use App\Erp\Sales\DocumentRuleException;
use App\Erp\Sales\TaxDeterminer;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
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
 * State changes of business documents (erp-plan 2.3):
 *
 *   POST /v1/business_documents/{id}/post      draft → posted (number, freeze)   sales_document.post
 *   POST /v1/business_documents/{id}/convert   {"type": "invoice"} → new draft   sales_document.create
 *   POST /v1/business_documents/{id}/cancel    posted → cancelled (+ storno)     sales_document.cancel
 *
 * Purchase orders and goods receipts: purchasing.create to draft and convert,
 * purchasing.approve to post, send and cancel (BusinessDocumentType::capability).
 *   GET  /v1/business_documents/{id}/tax_suggestions   treatment + fitting codes
 *   GET  /v1/business_documents/{id}/pdf       archived PDF (posted) or preview (draft)
 *
 * A document the caller cannot see, or one in a workspace without the sales
 * module, is 404. Rule violations answer 422 (missing input) or 409 (wrong
 * state) with a message in the caller's language.
 */
final class BusinessDocumentActionsController
{
    private const string REQ = '[0-9a-f-]{36}';

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly BusinessDocumentPoster $poster,
        private readonly BusinessDocumentConverter $converter,
        private readonly BusinessDocumentCanceller $canceller,
        private readonly TaxDeterminer $taxes,
        private readonly TranslatorInterface $translator,
        private readonly BusinessDocumentPdf $pdf,
        private readonly BusinessDocumentMailer $mailer,
    ) {}

    #[Route(path: '/v1/business_documents/{id}/post', name: 'api_business_document_post', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function post(string $id): JsonResponse
    {
        $document = $this->document($id, 'post');

        return $this->run(function () use ($document): JsonResponse {
            $this->poster->post($document, $this->user());
            $this->pdf->archiveQuietly($document);

            return new JsonResponse($this->summary($document));
        });
    }

    #[Route(path: '/v1/business_documents/{id}/convert', name: 'api_business_document_convert', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function convert(string $id, Request $request): JsonResponse
    {
        $document = $this->document($id, 'create');
        $body = json_decode($request->getContent() ?: '{}', true);
        $target = \is_array($body) && \is_string($body['type'] ?? null) ? BusinessDocumentType::tryFrom($body['type']) : null;
        if ($target === null) {
            return $this->problem(422, 'Choose the type of the new document.');
        }

        return $this->run(fn (): JsonResponse => new JsonResponse($this->summary($this->converter->convert($document, $target)), 201));
    }

    #[Route(path: '/v1/business_documents/{id}/cancel', name: 'api_business_document_cancel', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function cancel(string $id): JsonResponse
    {
        $document = $this->document($id, 'cancel');

        return $this->run(function () use ($document): JsonResponse {
            $storno = $this->canceller->cancel($document, $this->user());
            if ($storno !== null) {
                $this->pdf->archiveQuietly($storno);
            }

            return new JsonResponse([
                'document' => $this->summary($document),
                'cancellation' => $storno !== null ? $this->summary($storno) : null,
            ]);
        });
    }

    /** Purchase orders (E6c): the rest will not come — no longer on order, no more receipts. */
    #[Route(path: '/v1/business_documents/{id}/close', name: 'api_business_document_close', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function close(string $id): JsonResponse
    {
        return $this->setClosed($this->document($id, 'post'), true);
    }

    #[Route(path: '/v1/business_documents/{id}/reopen', name: 'api_business_document_reopen', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function reopen(string $id): JsonResponse
    {
        return $this->setClosed($this->document($id, 'post'), false);
    }

    private function setClosed(BusinessDocument $document, bool $close): JsonResponse
    {
        if ($document->getType() !== BusinessDocumentType::PurchaseOrder) {
            return $this->problem(422, 'Only purchase orders are closed.');
        }
        if ($document->getStatus() !== BusinessDocumentStatus::Posted) {
            return $this->problem(409, 'Only an ordered purchase order can be closed or reopened.');
        }
        if (($document->getClosedAt() !== null) === $close) {
            return $this->problem(409, $close ? 'The purchase order is already closed.' : 'The purchase order is open.');
        }
        $document->markClosed($close ? new \DateTimeImmutable() : null);
        $this->em->flush();

        return new JsonResponse($this->summary($document) + ['closedAt' => $document->getClosedAt()?->format(\DATE_ATOM)]);
    }

    #[Route(path: '/v1/business_documents/{id}/tax_suggestions', name: 'api_business_document_tax_suggestions', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function taxSuggestions(string $id): JsonResponse
    {
        $document = $this->document($id, null);
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $document->getWorkspace()]);
        if ($seller === null) {
            return $this->problem(422, 'Fill in the company profile first (name, address, tax number) — it is printed on every document.');
        }

        return new JsonResponse([
            'treatment' => $this->taxes->treatment($seller, $document)->value,
            'taxCodes' => array_map(static fn (TaxCode $c) => '/v1/tax_codes/' . $c->getId()->toRfc4122(), $this->taxes->suggestions($seller, $document)),
            'convertInto' => array_map(static fn (BusinessDocumentType $t) => $t->value, BusinessDocumentConverter::targetsOf($document->getType())),
        ]);
    }

    #[Route(path: '/v1/business_documents/{id}/pdf', name: 'api_business_document_pdf', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function pdf(string $id, Request $request): Response
    {
        $document = $this->document($id, null);
        try {
            $bytes = $this->pdf->pdf($document);
        } catch (PdfUnavailableException) {
            return $this->problem(503, 'PDFs cannot be created right now. Try again later or ask an administrator to check the PDF service.');
        } catch (ArchivedPdfTamperedException) {
            return $this->problem(500, 'The archived PDF of this document was altered. Ask an administrator to restore it from a backup.');
        }
        $name = ($document->getNumber() ?? 'Entwurf-' . $document->getType()->value) . '.pdf';

        return new Response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(
                $request->query->getBoolean('download') ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
                $name,
                preg_replace('/[^A-Za-z0-9._-]/', '_', $name),
            ),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The archived XRechnung (CII) of a posted e-invoice — the same XML that is embedded in the PDF. */
    #[Route(path: '/v1/business_documents/{id}/xrechnung', name: 'api_business_document_xrechnung', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function xrechnung(string $id): Response
    {
        $document = $this->document($id, null);
        try {
            $xml = $this->pdf->einvoiceXml($document);
        } catch (ArchivedPdfTamperedException) {
            return $this->problem(500, 'The archived e-invoice of this document was altered. Ask an administrator to restore it from a backup.');
        }
        if ($xml === null) {
            return $this->problem(404, 'This document has no e-invoice.');
        }
        $name = $document->getNumber() . '.xml';

        return new Response($xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name)),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Route(path: '/v1/business_documents/{id}/email', name: 'api_business_document_email_draft', requirements: ['id' => self::REQ], methods: ['GET'])]
    public function emailDraft(string $id): JsonResponse
    {
        $document = $this->document($id, 'post');

        return new JsonResponse($this->mailer->draft($document, $this->user()));
    }

    #[Route(path: '/v1/business_documents/{id}/email', name: 'api_business_document_email', requirements: ['id' => self::REQ], methods: ['POST'])]
    public function email(string $id, Request $request): JsonResponse
    {
        $document = $this->document($id, 'post');
        $body = json_decode($request->getContent() ?: '{}', true);
        $body = \is_array($body) ? $body : [];
        $channelId = \is_string($body['channel'] ?? null) ? basename($body['channel']) : '';
        $channel = Uuid::isValid($channelId) ? $this->em->find(Channel::class, Uuid::fromString($channelId)) : null;
        $cc = array_values(array_filter(\is_array($body['cc'] ?? null) ? $body['cc'] : [], 'is_string'));

        return $this->run(function () use ($document, $channel, $body, $cc): JsonResponse {
            try {
                $message = $this->mailer->send(
                    $document,
                    $this->user(),
                    $channel,
                    \is_string($body['to'] ?? null) ? $body['to'] : '',
                    $cc,
                    \is_string($body['subject'] ?? null) ? $body['subject'] : '',
                    \is_string($body['body'] ?? null) ? $body['body'] : '',
                );
            } catch (PdfUnavailableException) {
                return $this->problem(503, 'PDFs cannot be created right now. Try again later or ask an administrator to check the PDF service.');
            } catch (ArchivedPdfTamperedException) {
                return $this->problem(500, 'The archived PDF of this document was altered. Ask an administrator to restore it from a backup.');
            }

            return new JsonResponse([
                'outboundMessage' => '/v1/outbound_messages/' . $message->getId()->toRfc4122(),
                'status' => $message->getStatus()->value,
                'sentAt' => $document->getSentAt()?->format(\DATE_ATOM),
            ], 202);
        });
    }

    /** @param callable(): JsonResponse $action */
    private function run(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (DocumentRuleException $e) {
            return $this->problem($e->conflict ? 409 : 422, $e->getMessage(), $e->parameters);
        }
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

    /** @return array<string, mixed> */
    private function summary(BusinessDocument $d): array
    {
        return [
            '@id' => '/v1/business_documents/' . $d->getId()->toRfc4122(),
            'id' => $d->getId()->toRfc4122(),
            'type' => $d->getType()->value,
            'status' => $d->getStatus()->value,
            'number' => $d->getNumber(),
            'grossMinor' => $d->getGrossMinor(),
            'currency' => $d->getCurrency(),
        ];
    }

    /** @param 'create'|'post'|'cancel'|null $action the type decides which right that needs */
    private function document(string $id, ?string $action): BusinessDocument
    {
        if (!$this->user() instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $document = $this->em->find(BusinessDocument::class, Uuid::fromString($id));
        if ($document === null
            || !$this->security->isGranted(WorktidePermission::VIEW, $document->getWorkspace())
            || !$this->security->isGranted($document->moduleAttribute(), $document->getWorkspace())) {
            throw new NotFoundHttpException('Document not found.');
        }
        if ($action !== null && !$this->security->isGranted($document->getType()->capability($action)->value, $document->getWorkspace())) {
            throw new AccessDeniedHttpException('You are not allowed to do this with documents.');
        }

        return $document;
    }

    private function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
