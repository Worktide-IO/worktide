<?php

declare(strict_types=1);

namespace App\Entity;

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
use App\Entity\Enum\BusinessDocumentLineType;
use App\Entity\Enum\TaxCategory;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\ModuleByDocumentType;
use App\Module\RequiresModule;
use App\Validator\FixedAfterCreate;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A line of a business document (erp-plan 2.3): an item with quantity,
 * price and tax, or a text line (heading, note).
 *
 * Product data is copied into the line (name, SKU, unit), so a later change
 * of the article never alters a document. The tax code is referenced while
 * drafting; its category and rate are copied, and posting freezes them.
 *
 * `sourceLine` points at the line of the preceding document (order line for
 * an invoice line …): the chain answers "how much is still open".
 *
 * Writable only while the document is a draft (PostedBusinessDocumentGuard).
 */
#[ORM\Entity]
#[ORM\Table(name: 'business_document_lines')]
#[ORM\Index(name: 'business_document_line_doc_idx', columns: ['document_id', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[ModuleByDocumentType('document.type')]
#[FixedAfterCreate(fields: ['document'])]
#[ApiResource(
    shortName: 'BusinessDocumentLine',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'document' => new QueryParameter(filter: new UuidExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['position']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "object.getDocument() === null or is_granted(object.getDocument().writeCapability(), object.getDocument().getWorkspace())",
        ),
        new Patch(
            security: "is_granted(object.getDocument().writeCapability(), object.getWorkspace())",
            securityPostDenormalize: "is_granted(object.getDocument().writeCapability(), object.getWorkspace())",
        ),
        new Delete(security: "is_granted(object.getDocument().writeCapability(), object.getWorkspace())"),
    ],
    order: ['position' => 'ASC'],
    paginationEnabled: false,
)]
class BusinessDocumentLine
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: BusinessDocument::class, inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?BusinessDocument $document = null;

    #[ORM\Column(type: 'string', length: 8, enumType: BusinessDocumentLineType::class)]
    private BusinessDocumentLineType $lineType = BusinessDocumentLineType::Item;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Product $product = null;

    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    private ?string $sku = null;

    #[ORM\Column(type: 'string', length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private string $name = '';

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 10000)]
    private ?string $description = null;

    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, options: ['default' => '1.0000'])]
    private string $quantity = '1';

    /** UN/ECE Rec. 20 unit code as ZUGFeRD expects (C62 piece, HUR hour, DAY, KGM …). */
    #[ORM\Column(type: 'string', length: 8, options: ['default' => 'C62'])]
    #[Assert\Regex(pattern: '/^[A-Z0-9]{1,8}$/', message: 'Use a unit code such as C62 (piece) or HUR (hour).')]
    private string $unit = 'C62';

    #[ORM\Column(type: 'decimal', precision: 19, scale: 4, options: ['default' => '0.0000'])]
    private string $unitPriceNet = '0';

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $discountPercent = null;

    #[ORM\ManyToOne(targetEntity: TaxCode::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?TaxCode $taxCode = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true, enumType: TaxCategory::class)]
    #[ApiProperty(writable: false)]
    private ?TaxCategory $taxCategory = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?string $taxRatePercent = null;

    /** Line net in minor units, from the totals calculator. */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    #[ApiProperty(writable: false)]
    private int|string $netMinor = 0;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    #[ApiProperty(writable: false)]
    private ?BusinessDocumentLine $sourceLine = null;

    /** The subscription this line bills (billing run, E3); with the period it covers. */
    #[ORM\ManyToOne(targetEntity: ServiceAssignment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?ServiceAssignment $serviceAssignment = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $periodStart = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $periodEnd = null;

    #[ORM\PrePersist]
    public function syncWorkspace(): void
    {
        if ($this->document !== null) {
            $this->workspace = $this->document->getWorkspace();
        }
    }

    #[Assert\Callback]
    public function validateLine(ExecutionContextInterface $context): void
    {
        foreach (['quantity' => $this->quantity, 'unitPriceNet' => $this->unitPriceNet] as $path => $raw) {
            if (!self::isDecimal($raw, $path === 'quantity' ? 11 : 15, 4)) {
                $context->buildViolation('Enter a number with at most four decimals.')->atPath($path)->addViolation();
            }
        }
        if ($this->discountPercent !== null && (!self::isDecimal($this->discountPercent, 3, 2) || BigDecimal::of($this->discountPercent)->isNegative() || BigDecimal::of($this->discountPercent)->isGreaterThan(100))) {
            $context->buildViolation('The discount must be between 0 and 100 %.')->atPath('discountPercent')->addViolation();
        }
        if ($this->lineType === BusinessDocumentLineType::Item && $this->taxCode === null) {
            $context->buildViolation('Choose a tax code.')->atPath('taxCode')->addViolation();
        }
        $ws = $this->document?->getWorkspace();
        if ($ws === null) {
            return;
        }
        if ($this->taxCode !== null && $this->taxCode->getWorkspace() !== $ws) {
            $context->buildViolation('This tax code belongs to another workspace.')->atPath('taxCode')->addViolation();
        }
        if ($this->product !== null && $this->product->getWorkspace() !== $ws) {
            $context->buildViolation('This product belongs to another workspace.')->atPath('product')->addViolation();
        }
    }

    private static function isDecimal(string $raw, int $intDigits, int $fracDigits): bool
    {
        if (preg_match('/^-?\d{1,' . $intDigits . '}(\.\d{1,' . $fracDigits . '})?$/', $raw) !== 1) {
            return false;
        }
        try {
            BigDecimal::of($raw);
        } catch (MathException) {
            return false;
        }

        return true;
    }

    /**
     * Net unit price after the line discount, exact (no rounding): the
     * calculator rounds once, on quantity × this price.
     */
    public function effectiveUnitPrice(): string
    {
        $price = BigDecimal::of($this->unitPriceNet);
        if ($this->discountPercent === null) {
            return (string) $price;
        }

        return (string) $price->multipliedBy(BigDecimal::of(100)->minus($this->discountPercent))->dividedBy(100, 6);
    }

    public function isItem(): bool { return $this->lineType === BusinessDocumentLineType::Item; }

    public function getDocument(): ?BusinessDocument { return $this->document; }
    public function setDocument(?BusinessDocument $d): self { $this->document = $d; return $this; }
    public function getLineType(): BusinessDocumentLineType { return $this->lineType; }
    public function setLineType(BusinessDocumentLineType $t): self { $this->lineType = $t; return $this; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): self { $this->position = $p; return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $p): self { $this->product = $p; return $this; }
    public function getSku(): ?string { return $this->sku; }
    public function setSku(?string $s): self { $this->sku = $s === null || trim($s) === '' ? null : trim($s); return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): self { $this->name = trim($n); return $this; }
    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $d): self { $this->description = $d === null || trim($d) === '' ? null : $d; return $this; }
    public function getQuantity(): string { return $this->quantity; }
    public function setQuantity(string|int|float $q): self { $this->quantity = str_replace(',', '.', trim((string) $q)); return $this; }
    public function getUnit(): string { return $this->unit; }
    public function setUnit(string $u): self { $this->unit = strtoupper(trim($u)); return $this; }
    public function getUnitPriceNet(): string { return $this->unitPriceNet; }
    public function setUnitPriceNet(string|int|float $p): self { $this->unitPriceNet = str_replace(',', '.', trim((string) $p)); return $this; }
    public function getDiscountPercent(): ?string { return $this->discountPercent; }
    public function setDiscountPercent(string|int|float|null $d): self { $this->discountPercent = $d === null || trim((string) $d) === '' ? null : str_replace(',', '.', trim((string) $d)); return $this; }
    public function getTaxCode(): ?TaxCode { return $this->taxCode; }
    public function setTaxCode(?TaxCode $t): self { $this->taxCode = $t; return $this; }
    public function getTaxCategory(): ?TaxCategory { return $this->taxCategory; }
    public function getTaxRatePercent(): ?string { return $this->taxRatePercent; }
    public function getNetMinor(): int { return (int) $this->netMinor; }
    public function getSourceLine(): ?BusinessDocumentLine { return $this->sourceLine; }

    /** @internal BusinessDocumentConverter */
    public function setSourceLine(?BusinessDocumentLine $l): self { $this->sourceLine = $l; return $this; }

    public function getServiceAssignment(): ?ServiceAssignment { return $this->serviceAssignment; }
    public function getPeriodStart(): ?\DateTimeImmutable { return $this->periodStart; }
    public function getPeriodEnd(): ?\DateTimeImmutable { return $this->periodEnd; }

    /** @internal BillingRunExecutor */
    public function billSubscription(ServiceAssignment $assignment, \DateTimeImmutable $start, \DateTimeImmutable $end): self
    {
        $this->serviceAssignment = $assignment;
        $this->periodStart = $start;
        $this->periodEnd = $end;

        return $this;
    }

    /** @internal BusinessDocumentTotalsListener: copies the tax code while drafting */
    public function applyTax(?TaxCategory $category, ?string $ratePercent, int $netMinor): void
    {
        $this->taxCategory = $category;
        $this->taxRatePercent = $ratePercent;
        $this->netMinor = $netMinor;
    }
}
