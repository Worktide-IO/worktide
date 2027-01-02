<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\ModuleByDocumentType;
use App\Module\RequiresModule;
use App\Validator\FixedAfterCreate;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One sales document — quote, order, delivery note, invoice, credit note or
 * cancellation — in a single model (erp-plan 2.3).
 *
 * A draft is edited freely and has no number. Posting
 * (POST /v1/business_documents/{id}/post) allocates the number, copies
 * seller, customer and address into the document, stores a content hash and
 * freezes it: from then on neither the document nor its lines change
 * (GoBD; PostedBusinessDocumentGuard). Mistakes in a posted invoice are
 * corrected by cancelling it, which posts a cancellation document.
 *
 * Follow-up documents are created with POST …/convert; their lines point
 * at the lines they came from, so "what is still open" follows from the chain.
 *
 * Totals are recomputed on every flush from the lines
 * (BusinessDocumentTotalsListener) and stored, so lists do not load lines.
 */
#[ORM\Entity]
#[ORM\Table(name: 'business_documents')]
#[ORM\UniqueConstraint(name: 'business_document_number_uniq', columns: ['workspace_id', 'type', 'number'])]
#[ORM\Index(name: 'business_document_list_idx', columns: ['workspace_id', 'type', 'status', 'document_date'])]
#[ORM\Index(name: 'business_document_customer_idx', columns: ['customer_id', 'document_date'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[ModuleByDocumentType('type')]
#[FixedAfterCreate(fields: ['type'])]
#[ApiResource(
    shortName: 'BusinessDocument',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'customer' => new QueryParameter(filter: new UuidExactFilter()),
                'project' => new QueryParameter(filter: new UuidExactFilter()),
                'source' => new QueryParameter(filter: new UuidExactFilter()),
                'type' => new QueryParameter(filter: new ExactFilter()),
                'status' => new QueryParameter(filter: new ExactFilter()),
                'number' => new QueryParameter(filter: new PartialSearchFilter()),
                'dueDate' => new QueryParameter(filter: new DateFilter()),
                // Open items: exists[openMinor]=true&exists[settledOn]=false
                'exists[:property]' => new QueryParameter(filter: new ExistsFilter(), properties: ['openMinor', 'settledOn']),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['documentDate', 'number', 'grossMinor', 'dueDate', 'openMinor', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        // Sales and purchasing documents share the model; the type decides right and module.
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted(object.writeCapability(), object.getWorkspace()) and is_granted(object.moduleAttribute(), object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted(object.writeCapability(), object.getWorkspace())",
            securityPostDenormalize: "is_granted(object.writeCapability(), object.getWorkspace()) and is_granted(object.moduleAttribute(), object.getWorkspace())",
        ),
        // Drafts only — PostedBusinessDocumentGuard answers 409 for anything posted.
        new Delete(security: "is_granted(object.writeCapability(), object.getWorkspace())"),
    ],
    order: ['documentDate' => 'DESC', 'createdAt' => 'DESC'],
)]
class BusinessDocument
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    /** Purchasing (E6b): ordered from a supplier, received into a warehouse. */
    public const array PURCHASE_TYPES = [
        BusinessDocumentType::PurchaseOrder,
        BusinessDocumentType::GoodsReceipt,
    ];

    /** Document types of the sales module. */
    public const array SALES_TYPES = [
        BusinessDocumentType::Quote,
        BusinessDocumentType::Order,
        BusinessDocumentType::DeliveryNote,
        BusinessDocumentType::Invoice,
        BusinessDocumentType::CreditNote,
        BusinessDocumentType::Cancellation,
        BusinessDocumentType::DunningNotice,
    ];

    #[ORM\Column(type: 'string', length: 20, enumType: BusinessDocumentType::class)]
    private BusinessDocumentType $type = BusinessDocumentType::Quote;

    #[ORM\Column(type: 'string', length: 12, enumType: BusinessDocumentStatus::class)]
    #[ApiProperty(writable: false)]
    private BusinessDocumentStatus $status = BusinessDocumentStatus::Draft;

    /** Allocated when posting; null while a draft. */
    #[ORM\Column(type: 'string', length: 40, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $number = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull]
    private ?Customer $customer = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Project $project = null;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $documentDate;

    /** Leistungsdatum; null = same as the document date. With servicePeriodStart: the end of the Leistungszeitraum. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $serviceDate = null;

    /** Start of the Leistungszeitraum (§ 14 UStG); needs serviceDate as its end. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $servicePeriodStart = null;

    /** The billing run that drafted this invoice (E3); rolling the run back deletes its drafts. */
    #[ORM\ManyToOne(targetEntity: BillingRun::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?BillingRun $billingRun = null;

    /** Quotes: valid until. Invoices: due date, set from the payment term when posting if empty. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;

    /**
     * Invoices paid before they were issued (shop order, cash, PayPal …): the
     * PDF then says so instead of printing a transfer QR code. Part of the
     * posted content.
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $prepaidAt = null;

    /** How it was paid in advance, printed next to the date ("PayPal", "bar"). */
    #[ORM\Column(type: 'string', length: 60, nullable: true)]
    #[Assert\Length(max: 60)]
    private ?string $prepaidVia = null;

    /** Left empty on create: BusinessDocumentDefaults takes the customer's or the company's currency. */
    #[ORM\Column(type: 'string', length: 3)]
    #[Assert\Currency]
    private ?string $currency = null;

    #[ORM\ManyToOne(targetEntity: PaymentTerm::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?PaymentTerm $paymentTerm = null;

    /**
     * Where the goods leave from (E5c): a delivery note, or an invoice for
     * goods not delivered on a delivery note, books its tracked articles out
     * of this warehouse when posted. Empty: the default warehouse.
     */
    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Warehouse $warehouse = null;

    /**
     * Address block as printed: recipient, attention, addressLine1/2, zip,
     * city, country. Taken from the customer when created; editable in the
     * draft; frozen when posted.
     *
     * @var array<string, string|null>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $billingAddress = null;

    /** @var array<string, string|null>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $shippingAddress = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $subject = null;

    /** The customer's reference (order number, PO). */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $customerReference = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 10000)]
    private ?string $introText = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 10000)]
    private ?string $closingText = null;

    /** The document this one was converted from (quote → order → invoice …). */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    #[ApiProperty(writable: false)]
    private ?BusinessDocument $source = null;

    /** The invoice a cancellation or credit note corrects. */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    #[ApiProperty(writable: false)]
    private ?BusinessDocument $corrects = null;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    #[ApiProperty(writable: false)]
    private int|string $netMinor = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    #[ApiProperty(writable: false)]
    private int|string $taxMinor = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    #[ApiProperty(writable: false)]
    private int|string $grossMinor = 0;

    /** @var list<array{category: string, ratePercent: string, netMinor: int, taxMinor: int}> */
    #[ORM\Column(type: 'json')]
    #[ApiProperty(writable: false)]
    private array $taxBreakdown = [];

    /** @var array<string, mixed>|null seller as on the posted document */
    #[ORM\Column(type: 'json', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?array $sellerSnapshot = null;

    /** @var array<string, mixed>|null customer as on the posted document */
    #[ORM\Column(type: 'json', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?array $customerSnapshot = null;

    /** Payment term text as printed. */
    #[ORM\Column(type: 'text', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $paymentTermText = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $postedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?User $postedBy = null;

    /** SHA-256 over the posted content (BusinessDocumentHasher); proves it was not altered. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $contentHash = null;

    /**
     * The archived PDF of a posted document: written once, on first render
     * after posting, and served unchanged from then on (GoBD). Storage path
     * inside the file storage; not exposed.
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    private ?string $pdfPath = null;

    /** SHA-256 of the archived PDF bytes. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $pdfChecksum = null;

    /**
     * The archived e-invoice (XRechnung CII) of a posted invoice, credit note
     * or cancellation: the legally relevant original (GoBD), written once and
     * embedded byte for byte into the archived PDF. Storage path, not exposed.
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    private ?string $einvoicePath = null;

    /** SHA-256 of the archived e-invoice XML. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $einvoiceChecksum = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $cancelledAt = null;

    /**
     * Purchase orders (E6c): closed with a rest that will not come — what
     * was not received no longer counts as on order and cannot be received.
     * A bookkeeping mark, not a change of the document; it can be reopened.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $closedAt = null;

    /**
     * Receivables (erp-plan 2.6, E4): what is still owed on a posted invoice
     * (positive) or owed back on a credit note that corrects no invoice
     * (negative), after payments, credit notes and an advance payment.
     * Null for everything that is not a receivable. Maintained by
     * ReceivableLedger — never part of the posted content or its hash.
     */
    #[ORM\Column(type: 'bigint', nullable: true)]
    #[ApiProperty(writable: false)]
    private int|string|null $openMinor = null;

    /** The day the receivable was settled (last payment or credit); null while open. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $settledOn = null;

    /** Handed to accounting (E4d): the export that booked it, null until then. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $exportedAt = null;

    /** Dunning notices cancelled after the export: when their reversal was handed over. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $exportedCancellationAt = null;

    /** Invoices: the highest dunning level of a posted notice, 0 when never dunned (DunningState). */
    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    #[ApiProperty(writable: false)]
    private int $dunnedLevel = 0;

    /** Invoices: date of the latest posted dunning notice. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $dunnedOn = null;

    /**
     * Dunning notices: what the notice demands, frozen when it is posted —
     * level, the invoice with what was paid and is open, earlier unpaid fees,
     * the total and the new deadline. Printed and hashed.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?array $dunningSnapshot = null;

    /** Last time the document was handed to the mail sender (queued, not delivered). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $sentAt = null;

    /** @var Collection<int, BusinessDocumentLine> */
    #[ORM\OneToMany(targetEntity: BusinessDocumentLine::class, mappedBy: 'document', cascade: ['persist'], orphanRemoval: false)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    #[ApiProperty(writable: false)]
    private Collection $lines;

    public function __construct()
    {
        $this->documentDate = new \DateTimeImmutable('today');
        $this->lines = new ArrayCollection();
    }

    /** The right to draft documents of this type (security expressions). */
    public function writeCapability(): string
    {
        return $this->type->capability('create')->value;
    }

    /** `module:<code>` of the module this type belongs to (security expressions). */
    public function moduleAttribute(): string
    {
        return 'module:' . $this->type->module()->value;
    }

    #[Assert\Callback]
    public function validateDocument(ExecutionContextInterface $context): void
    {
        if (!\in_array($this->type, self::SALES_TYPES, true) && !\in_array($this->type, self::PURCHASE_TYPES, true)) {
            $context->buildViolation('This document type is not available yet.')->atPath('type')->addViolation();
        }
        if ($this->type === BusinessDocumentType::GoodsReceipt && $this->source === null) {
            $context->buildViolation('A goods receipt is created from a purchase order.')->atPath('type')->addViolation();
        }
        if ($this->status === BusinessDocumentStatus::Draft
            && \in_array($this->type, [BusinessDocumentType::Cancellation], true)
            && $this->corrects === null) {
            $context->buildViolation('A cancellation is created by cancelling an invoice.')->atPath('type')->addViolation();
        }
        if ($this->type === BusinessDocumentType::DunningNotice && $this->source === null) {
            $context->buildViolation('A dunning notice is created by the dunning run.')->atPath('type')->addViolation();
        }
        $ws = $this->workspace ?? null;
        if ($ws === null) {
            return;
        }
        if ($this->customer !== null && $this->customer->getWorkspace() !== $ws) {
            $context->buildViolation('This customer belongs to another workspace.')->atPath('customer')->addViolation();
        } elseif ($this->customer !== null && $this->type->isPurchase() && $this->isDraft() && !$this->customer->isVendor()) {
            $context->buildViolation('Mark the partner as supplier first.')->atPath('customer')->addViolation();
        }
        if ($this->project !== null && $this->project->getWorkspace() !== $ws) {
            $context->buildViolation('This project belongs to another workspace.')->atPath('project')->addViolation();
        }
        if ($this->paymentTerm !== null && $this->paymentTerm->getWorkspace() !== $ws) {
            $context->buildViolation('This payment term belongs to another workspace.')->atPath('paymentTerm')->addViolation();
        }
        if ($this->warehouse !== null && $this->warehouse->getWorkspace() !== $ws) {
            $context->buildViolation('This warehouse belongs to another workspace.')->atPath('warehouse')->addViolation();
        }
        if ($this->servicePeriodStart !== null && ($this->serviceDate === null || $this->servicePeriodStart > $this->serviceDate)) {
            $context->buildViolation('The service period needs an end on or after its start.')->atPath('servicePeriodStart')->addViolation();
        }
        foreach (['billingAddress' => $this->billingAddress, 'shippingAddress' => $this->shippingAddress] as $path => $address) {
            if ($address !== null && self::cleanAddress($address) === null) {
                $context->buildViolation('Use recipient, attention, addressLine1, addressLine2, zip, city and country.')->atPath($path)->addViolation();
            }
        }
    }

    /**
     * Keeps the known keys as trimmed strings; null when anything else is sent.
     *
     * @param array<mixed> $address
     * @return array<string, string|null>|null
     */
    public static function cleanAddress(array $address): ?array
    {
        $keys = ['recipient', 'attention', 'addressLine1', 'addressLine2', 'zip', 'city', 'country'];
        if (array_diff(array_keys($address), $keys) !== []) {
            return null;
        }
        $out = [];
        foreach ($keys as $k) {
            $v = $address[$k] ?? null;
            if ($v !== null && !\is_string($v)) {
                return null;
            }
            $v = $v === null ? null : trim($v);
            $out[$k] = $v === '' ? null : ($k === 'country' ? strtoupper((string) $v) : $v);
        }

        return $out;
    }

    public function isDraft(): bool { return $this->status === BusinessDocumentStatus::Draft; }

    public function getType(): BusinessDocumentType { return $this->type; }
    public function setType(BusinessDocumentType $type): self { $this->type = $type; return $this; }
    public function getStatus(): BusinessDocumentStatus { return $this->status; }
    public function getNumber(): ?string { return $this->number; }
    public function getCustomer(): ?Customer { return $this->customer; }
    public function setCustomer(?Customer $customer): self { $this->customer = $customer; return $this; }
    public function getProject(): ?Project { return $this->project; }
    public function setProject(?Project $project): self { $this->project = $project; return $this; }
    public function getDocumentDate(): \DateTimeImmutable { return $this->documentDate; }
    public function setDocumentDate(\DateTimeImmutable $d): self { $this->documentDate = $d; return $this; }
    public function getServiceDate(): ?\DateTimeImmutable { return $this->serviceDate; }
    public function setServiceDate(?\DateTimeImmutable $d): self { $this->serviceDate = $d; return $this; }
    public function getServicePeriodStart(): ?\DateTimeImmutable { return $this->servicePeriodStart; }
    public function setServicePeriodStart(?\DateTimeImmutable $d): self { $this->servicePeriodStart = $d; return $this; }
    public function getBillingRun(): ?BillingRun { return $this->billingRun; }
    /** @internal BillingRunExecutor */
    public function setBillingRun(?BillingRun $run): self { $this->billingRun = $run; return $this; }
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function getPrepaidAt(): ?\DateTimeImmutable { return $this->prepaidAt; }
    public function setPrepaidAt(?\DateTimeImmutable $d): self { $this->prepaidAt = $d; return $this; }
    public function getPrepaidVia(): ?string { return $this->prepaidVia; }
    public function setPrepaidVia(?string $v): self { $v = $v === null ? null : trim($v); $this->prepaidVia = $v === '' ? null : $v; return $this; }
    public function setDueDate(?\DateTimeImmutable $d): self { $this->dueDate = $d; return $this; }
    public function getCurrency(): string { return $this->currency ?? 'EUR'; }
    public function hasCurrency(): bool { return $this->currency !== null; }
    public function setCurrency(string $c): self { $this->currency = strtoupper(trim($c)); return $this; }
    public function getWarehouse(): ?Warehouse { return $this->warehouse; }
    public function setWarehouse(?Warehouse $w): self { $this->warehouse = $w; return $this; }
    public function getPaymentTerm(): ?PaymentTerm { return $this->paymentTerm; }
    public function setPaymentTerm(?PaymentTerm $t): self { $this->paymentTerm = $t; return $this; }
    /** @return array<string, string|null>|null */
    public function getBillingAddress(): ?array { return $this->billingAddress; }
    /** @param array<mixed>|null $a */
    public function setBillingAddress(?array $a): self { $this->billingAddress = $a === null ? null : (self::cleanAddress($a) ?? $a); return $this; }
    /** @return array<string, string|null>|null */
    public function getShippingAddress(): ?array { return $this->shippingAddress; }
    /** @param array<mixed>|null $a */
    public function setShippingAddress(?array $a): self { $this->shippingAddress = $a === null ? null : (self::cleanAddress($a) ?? $a); return $this; }
    public function getSubject(): ?string { return $this->subject; }
    public function setSubject(?string $s): self { $this->subject = $s === null || trim($s) === '' ? null : trim($s); return $this; }
    public function getCustomerReference(): ?string { return $this->customerReference; }
    public function setCustomerReference(?string $s): self { $this->customerReference = $s === null || trim($s) === '' ? null : trim($s); return $this; }
    public function getIntroText(): ?string { return $this->introText; }
    public function setIntroText(?string $s): self { $this->introText = $s === null || trim($s) === '' ? null : $s; return $this; }
    public function getClosingText(): ?string { return $this->closingText; }
    public function setClosingText(?string $s): self { $this->closingText = $s === null || trim($s) === '' ? null : $s; return $this; }
    public function getSource(): ?BusinessDocument { return $this->source; }
    public function getCorrects(): ?BusinessDocument { return $this->corrects; }
    public function getOpenMinor(): ?int { return $this->openMinor === null ? null : (int) $this->openMinor; }
    public function getSettledOn(): ?\DateTimeImmutable { return $this->settledOn; }

    /** @internal ReceivableLedger only */
    public function getExportedAt(): ?\DateTimeImmutable { return $this->exportedAt; }
    public function getExportedCancellationAt(): ?\DateTimeImmutable { return $this->exportedCancellationAt; }

    /** @internal AccountingExporter only */
    public function markExported(?\DateTimeImmutable $at): void { $this->exportedAt = $at; }

    /** @internal AccountingExporter only */
    public function markCancellationExported(?\DateTimeImmutable $at): void { $this->exportedCancellationAt = $at; }

    public function getDunnedLevel(): int { return $this->dunnedLevel; }
    public function getDunnedOn(): ?\DateTimeImmutable { return $this->dunnedOn; }

    /** @internal DunningState only */
    public function markDunned(int $level, ?\DateTimeImmutable $on): void
    {
        $this->dunnedLevel = $level;
        $this->dunnedOn = $on;
    }

    /** @return array<string, mixed>|null */
    public function getDunningSnapshot(): ?array { return $this->dunningSnapshot; }

    /** @internal DunningState only, while the notice is a draft */
    public function setDunningSnapshot(?array $snapshot): void { $this->dunningSnapshot = $snapshot; }

    public function settle(?int $openMinor, ?\DateTimeImmutable $settledOn): void
    {
        $this->openMinor = $openMinor;
        $this->settledOn = $settledOn;
    }
    public function getNetMinor(): int { return (int) $this->netMinor; }
    public function getTaxMinor(): int { return (int) $this->taxMinor; }
    public function getGrossMinor(): int { return (int) $this->grossMinor; }
    /** @return list<array{category: string, ratePercent: string, netMinor: int, taxMinor: int}> */
    public function getTaxBreakdown(): array { return $this->taxBreakdown; }
    /** @return array<string, mixed>|null */
    public function getSellerSnapshot(): ?array { return $this->sellerSnapshot; }
    /** @return array<string, mixed>|null */
    public function getCustomerSnapshot(): ?array { return $this->customerSnapshot; }

    /** For lists: the name printed on a posted document, the customer's current name on a draft. */
    public function getCustomerName(): ?string
    {
        return $this->customerSnapshot['name'] ?? $this->customer?->getName();
    }
    public function getPaymentTermText(): ?string { return $this->paymentTermText; }
    public function getPostedAt(): ?\DateTimeImmutable { return $this->postedAt; }
    public function getPostedBy(): ?User { return $this->postedBy; }
    public function getContentHash(): ?string { return $this->contentHash; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getSentAt(): ?\DateTimeImmutable { return $this->sentAt; }
    public function getPdfPath(): ?string { return $this->pdfPath; }
    public function getPdfChecksum(): ?string { return $this->pdfChecksum; }
    /** @return Collection<int, BusinessDocumentLine> */
    public function getLines(): Collection { return $this->lines; }

    /** @internal BusinessDocumentTotalsListener */
    public function applyTotals(int $net, int $tax, int $gross, array $breakdown): void
    {
        $this->netMinor = $net;
        $this->taxMinor = $tax;
        $this->grossMinor = $gross;
        $this->taxBreakdown = $breakdown;
    }

    /** @internal BusinessDocumentConverter */
    public function linkTo(?BusinessDocument $source, ?BusinessDocument $corrects): void
    {
        $this->source = $source;
        $this->corrects = $corrects;
    }

    /**
     * @internal BusinessDocumentPoster — the only way to leave the draft state.
     * @param array<string, mixed> $seller
     * @param array<string, mixed> $customer
     */
    public function markPosted(string $number, array $seller, array $customer, ?string $paymentTermText, ?User $by, \DateTimeImmutable $at): void
    {
        $this->number = $number;
        $this->sellerSnapshot = $seller;
        $this->customerSnapshot = $customer;
        $this->paymentTermText = $paymentTermText;
        $this->postedBy = $by;
        $this->postedAt = $at;
        $this->status = BusinessDocumentStatus::Posted;
    }

    /** @internal BusinessDocumentPoster, after the lines are final */
    public function sealWith(string $hash): void
    {
        $this->contentHash = $hash;
    }

    /** @internal BusinessDocumentCanceller */
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }

    /** @internal BusinessDocumentActionsController — null reopens */
    public function markClosed(?\DateTimeImmutable $at): void
    {
        $this->closedAt = $at;
    }

    public function markCancelled(\DateTimeImmutable $at): void
    {
        $this->status = BusinessDocumentStatus::Cancelled;
        $this->cancelledAt = $at;
    }

    /** @internal BusinessDocumentPdf — once; PostedBusinessDocumentGuard refuses a second archive */
    public function archivePdf(string $path, string $checksum): void
    {
        $this->pdfPath = $path;
        $this->pdfChecksum = $checksum;
    }

    public function archiveEinvoice(string $path, string $checksum): void
    {
        $this->einvoicePath = $path;
        $this->einvoiceChecksum = $checksum;
    }

    public function getEinvoicePath(): ?string { return $this->einvoicePath; }
    public function getEinvoiceChecksum(): ?string { return $this->einvoiceChecksum; }

    /** @internal BusinessDocumentMailer */
    public function markSent(\DateTimeImmutable $at): void
    {
        $this->sentAt = $at;
    }
}
