<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\IncomingInvoiceStatus;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An incoming e-invoice (XRechnung or ZUGFeRD, CII or UBL) — from a mail in a
 * shared mailbox or an upload. Everything read from the invoice is fixed:
 * the received file is archived unchanged with its checksum (GoBD) and the
 * extracted data is never edited. Staff only assign the supplier, add a note
 * and approve or reject it. There is no delete; a wrong import is rejected.
 *
 * Creation goes through the import endpoints, not a plain POST.
 */
#[ORM\Entity]
#[ORM\Table(name: 'incoming_invoices')]
#[ORM\UniqueConstraint(name: 'incoming_invoice_uniq', columns: ['workspace_id', 'seller_key', 'document_number'])]
#[ORM\Index(name: 'incoming_invoice_list_idx', columns: ['workspace_id', 'status', 'issue_date'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::EInvoice)]
#[ApiResource(
    shortName: 'IncomingInvoice',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'supplier' => new QueryParameter(filter: new UuidExactFilter()),
                'status' => new QueryParameter(filter: new ExactFilter()),
                'documentNumber' => new QueryParameter(filter: new PartialSearchFilter()),
                'sellerName' => new QueryParameter(filter: new PartialSearchFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['issueDate', 'dueDate', 'grossMinor', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('incoming_invoice.capture', object.getWorkspace())"),
        new Patch(
            security: "is_granted('incoming_invoice.capture', object.getWorkspace())",
            securityPostDenormalize: "is_granted('incoming_invoice.capture', object.getWorkspace())",
        ),
    ],
    order: ['createdAt' => 'DESC'],
)]
class IncomingInvoice
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 10, enumType: IncomingInvoiceStatus::class)]
    #[ApiProperty(writable: false)]
    private IncomingInvoiceStatus $status = IncomingInvoiceStatus::Received;

    /** The supplier record; matched by VAT ID / tax number on import, else assigned by hand. */
    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Customer $supplier = null;

    /** The inbox message it came from; null for uploads. */
    #[ORM\ManyToOne(targetEntity: InboundEvent::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?InboundEvent $sourceEvent = null;

    #[ORM\Column(length: 100)]
    #[ApiProperty(writable: false)]
    private string $documentNumber = '';

    /** UNTDID 1001: 380 invoice, 381 credit note, 384 corrected invoice, … */
    #[ORM\Column(length: 3)]
    #[ApiProperty(writable: false)]
    private string $typeCode = '380';

    #[ORM\Column(type: 'date_immutable')]
    #[ApiProperty(writable: false)]
    private \DateTimeImmutable $issueDate;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(length: 3)]
    #[ApiProperty(writable: false)]
    private string $currency = 'EUR';

    #[ORM\Column(type: 'bigint')]
    #[ApiProperty(writable: false)]
    private int|string $netMinor = 0;

    #[ORM\Column(type: 'bigint')]
    #[ApiProperty(writable: false)]
    private int|string $taxMinor = 0;

    #[ORM\Column(type: 'bigint')]
    #[ApiProperty(writable: false)]
    private int|string $grossMinor = 0;

    /** What is still to be paid (gross minus prepaid). */
    #[ORM\Column(type: 'bigint')]
    #[ApiProperty(writable: false)]
    private int|string $duePayableMinor = 0;

    #[ORM\Column(length: 200)]
    #[ApiProperty(writable: false)]
    private string $sellerName = '';

    #[ORM\Column(length: 40, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $sellerVatId = null;

    #[ORM\Column(length: 40, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $sellerTaxNumber = null;

    /** Duplicate key: VAT ID, else tax number, else the normalised name. */
    #[ORM\Column(length: 200)]
    #[ApiProperty(readable: false, writable: false)]
    private string $sellerKey = '';

    #[ORM\Column(length: 34, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $payeeIban = null;

    #[ORM\Column(length: 140, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $paymentReference = null;

    #[ORM\Column(length: 200, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $buyerReference = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $paymentTerms = null;

    /** Specification identifier (BT-24), e.g. the XRechnung or ZUGFeRD profile URN. */
    #[ORM\Column(length: 200)]
    #[ApiProperty(writable: false)]
    private string $profile = '';

    /** cii | ubl */
    #[ORM\Column(length: 3)]
    #[ApiProperty(writable: false)]
    private string $syntax = 'cii';

    /**
     * @var list<array{name: string, description: ?string, sku: ?string, quantity: float, unit: ?string, netPrice: float, lineNetMinor: int, taxCategory: ?string, taxRatePercent: ?float}>
     */
    #[ORM\Column(name: 'line_items', type: 'json')] // `lines` is reserved in MySQL
    #[ApiProperty(writable: false)]
    private array $lines = [];

    /** @var list<array{category: string, ratePercent: float, basisMinor: int, taxMinor: int}> */
    #[ORM\Column(type: 'json')]
    #[ApiProperty(writable: false)]
    private array $taxBreakdown = [];

    /** Plausibility findings of the import (totals, buyer), shown for review. @var list<string> */
    #[ORM\Column(type: 'json')]
    #[ApiProperty(writable: false)]
    private array $warnings = [];

    /** The received file (PDF or XML), archived unchanged. */
    #[ORM\Column(length: 255)]
    #[ApiProperty(readable: false, writable: false)]
    private string $originalPath = '';

    #[ORM\Column(length: 255)]
    #[ApiProperty(writable: false)]
    private string $originalFilename = '';

    #[ORM\Column(length: 100)]
    #[ApiProperty(writable: false)]
    private string $originalMimeType = '';

    #[ORM\Column(length: 64)]
    #[ApiProperty(writable: false)]
    private string $originalChecksum = '';

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 2000)]
    private ?string $note = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?User $decidedBy = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $rejectionReason = null;

    public function __construct()
    {
        $this->issueDate = new \DateTimeImmutable('today');
    }

    /**
     * @param array<string, mixed> $data extracted invoice data, see {@see \App\Erp\EInvoice\IncomingEInvoiceReader}
     */
    public static function fromExtract(array $data, string $path, string $filename, string $mimeType, string $checksum): self
    {
        $i = new self();
        foreach (['documentNumber', 'typeCode', 'issueDate', 'dueDate', 'currency', 'netMinor', 'taxMinor', 'grossMinor', 'duePayableMinor',
            'sellerName', 'sellerVatId', 'sellerTaxNumber', 'sellerKey', 'payeeIban', 'paymentReference', 'buyerReference', 'paymentTerms',
            'profile', 'syntax', 'lines', 'taxBreakdown', 'warnings'] as $field) {
            $i->{$field} = $data[$field];
        }
        $i->originalPath = $path;
        $i->originalFilename = mb_substr($filename, 0, 255);
        $i->originalMimeType = mb_substr($mimeType, 0, 100);
        $i->originalChecksum = $checksum;

        return $i;
    }

    #[Assert\Callback]
    public function validateSupplier(ExecutionContextInterface $context): void
    {
        $ws = $this->workspace ?? null;
        if ($this->supplier !== null && $ws !== null && $this->supplier->getWorkspace() !== $ws) {
            $context->buildViolation('This supplier belongs to another workspace.')->atPath('supplier')->addViolation();
        }
    }

    public function decide(IncomingInvoiceStatus $status, User $by, ?string $reason, \DateTimeImmutable $at): void
    {
        $this->status = $status;
        $this->decidedBy = $by;
        $this->decidedAt = $at;
        $this->rejectionReason = $reason;
    }

    /** Shown in lists without a second request: the assigned supplier, else the name on the invoice. */
    #[ApiProperty(writable: false)]
    public function getSupplierName(): string
    {
        return $this->supplier?->getName() ?? $this->sellerName;
    }

    #[ApiProperty(writable: false)]
    public function getDecidedByName(): ?string
    {
        return $this->decidedBy?->getFullName();
    }

    public function getStatus(): IncomingInvoiceStatus { return $this->status; }
    public function getSupplier(): ?Customer { return $this->supplier; }
    public function setSupplier(?Customer $supplier): self { $this->supplier = $supplier; return $this; }
    public function getSourceEvent(): ?InboundEvent { return $this->sourceEvent; }
    public function setSourceEvent(?InboundEvent $event): self { $this->sourceEvent = $event; return $this; }
    public function getDocumentNumber(): string { return $this->documentNumber; }
    public function getTypeCode(): string { return $this->typeCode; }
    public function getIssueDate(): \DateTimeImmutable { return $this->issueDate; }
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function getCurrency(): string { return $this->currency; }
    public function getNetMinor(): int { return (int) $this->netMinor; }
    public function getTaxMinor(): int { return (int) $this->taxMinor; }
    public function getGrossMinor(): int { return (int) $this->grossMinor; }
    public function getDuePayableMinor(): int { return (int) $this->duePayableMinor; }
    public function getSellerName(): string { return $this->sellerName; }
    public function getSellerVatId(): ?string { return $this->sellerVatId; }
    public function getSellerTaxNumber(): ?string { return $this->sellerTaxNumber; }
    public function getSellerKey(): string { return $this->sellerKey; }
    public function getPayeeIban(): ?string { return $this->payeeIban; }
    public function getPaymentReference(): ?string { return $this->paymentReference; }
    public function getBuyerReference(): ?string { return $this->buyerReference; }
    public function getPaymentTerms(): ?string { return $this->paymentTerms; }
    public function getProfile(): string { return $this->profile; }
    public function getSyntax(): string { return $this->syntax; }
    /** @return list<array<string, mixed>> */
    public function getLines(): array { return $this->lines; }
    /** @return list<array<string, mixed>> */
    public function getTaxBreakdown(): array { return $this->taxBreakdown; }
    /** @return list<string> */
    public function getWarnings(): array { return $this->warnings; }
    public function getOriginalPath(): string { return $this->originalPath; }
    public function getOriginalFilename(): string { return $this->originalFilename; }
    public function getOriginalMimeType(): string { return $this->originalMimeType; }
    public function getOriginalChecksum(): string { return $this->originalChecksum; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $note): self { $note = $note === null ? null : trim($note); $this->note = $note === '' ? null : $note; return $this; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getRejectionReason(): ?string { return $this->rejectionReason; }
}
