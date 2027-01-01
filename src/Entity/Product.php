<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\RangeFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\AttributeValueFilter;
use App\ApiPlatform\Filter\JsonAttributeFilter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\ProductStatus;
use App\Entity\Enum\ProductType;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TaggableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\TranslatableTrait;
use App\Entity\Trait\VersionedTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\ProductRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Brick\Math\BigDecimal;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An item in the agency's own catalogue of offerings — either a versioned
 * `product` (carries {@see ProductVersion} releases) or a versionless
 * `service`. Catalogued so offerings can be assigned to customers
 * ({@see CustomerProduct}) and later drive update/upgrade outreach.
 *
 * {@see self::$slug} is the stable per-workspace key; {@see self::$latestVersion}
 * is maintained by {@see \App\Service\Catalog\ProductCatalogService} as new
 * versions ship, so "who is behind the latest version?" needs no scan.
 */
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table(name: 'products')]
#[ORM\UniqueConstraint(name: 'product_ws_slug_uniq', columns: ['workspace_id', 'slug'])]
#[ORM\Index(name: 'product_workspace_idx', columns: ['workspace_id'])]
#[ORM\Index(name: 'product_type_idx', columns: ['type'])]
#[ORM\Index(name: 'product_parent_idx', columns: ['parent_id'])]
#[ORM\Index(name: 'product_sku_idx', columns: ['sku'])]
#[ORM\Index(name: 'product_variant_parent_idx', columns: ['variant_parent_id'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'Product',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'id' => new QueryParameter(filter: new UuidExactFilter()),
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'slug' => new QueryParameter(filter: new ExactFilter()),
                'type' => new QueryParameter(filter: new ExactFilter()),
                'status' => new QueryParameter(filter: new ExactFilter()),
                'name' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'sku' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'category' => new QueryParameter(filter: new ExactFilter()),
                'tags.id' => new QueryParameter(filter: new UuidExactFilter(), property: 'tags.id'),
                'parent' => new QueryParameter(filter: new UuidExactFilter()),
                'variantParent' => new QueryParameter(filter: new UuidExactFilter()),
                'gtin' => new QueryParameter(filter: new ExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name', 'position', 'createdAt', 'sku', 'priceCents', 'stockQty', 'syncedAt']),
                'priceCents' => new QueryParameter(filter: new RangeFilter()),
                'stockQty' => new QueryParameter(filter: new RangeFilter()),
                'exists[:property]' => new QueryParameter(filter: new ExistsFilter(), properties: ['parent', 'variantParent']),
                'attr' => new QueryParameter(filter: new JsonAttributeFilter()),
                'av' => new QueryParameter(filter: new AttributeValueFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(security: "is_granted('ROLE_USER')"),
        new Patch(security: "is_granted('EDIT', object.getWorkspace())"),
        new Delete(security: "is_granted('EDIT', object.getWorkspace())"),
    ],
    mercure: true,
)]
// Facet by arbitrary attribute keys: ?attr[Hersteller]=X&attr[Steuer][]=19% …
class Product implements TranslatableInterface, TaggableInterface
{
    use TranslatableTrait;
    use TaggableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use WorkspaceScopedTrait;
    use VersionedTrait;
    use AuditableTrait;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    private string $name;

    /** Stable lowercase key, unique per workspace. */
    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9][a-z0-9_-]*$/', message: 'Slug must be lowercase letters, digits, dash or underscore.')]
    private string $slug;

    #[ORM\Column(length: 12, enumType: ProductType::class)]
    private ProductType $type = ProductType::Product;

    #[ORM\Column(length: 12, enumType: ProductStatus::class, options: ['default' => 'active'])]
    private ProductStatus $status = ProductStatus::Active;

    #[ApiProperty]
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ApiProperty]
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $category = null;

    /** Parent node for tree-like categorisation. */
    #[ApiProperty]
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Product $parent = null;

    /** @var Collection<int, Product> */
    #[ApiProperty]
    #[ORM\OneToMany(mappedBy: 'parent', targetEntity: self::class)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending, 'name' => \SortDirection::Ascending])]
    private Collection $children;

    /** Sort order among siblings. */
    #[ApiProperty]
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    /** Multi-language marketing copy: {"de": "...", "en": "..."} */
    #[ApiProperty]
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $marketingText = null;

    /** Media attachments: [{"url": "...", "type": "image|video", "caption": "..."}] */
    #[ApiProperty]
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $mediaRefs = null;

    /** Article / matching key for cross-system reconciliation (e.g. ERP article number). */
    #[ApiProperty]
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sku = null;

    /** Net sales price in minor units (cents) — app-wide money convention (see ServiceVersion). */
    #[ApiProperty]
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $priceCents = null;

    /** ISO-4217 currency (lowercase) accompanying {@see self::$priceCents}. */
    #[ApiProperty]
    #[ORM\Column(length: 3, nullable: true)]
    private ?string $currency = null;

    /**
     * Current available stock quantity — volatile; kept as a column so it
     * stays sort/filterable. Exact decimal (four places, e.g. "12.5000"), not
     * a float: 0.1 + 0.2 must not drift once stock movements add up (E5).
     */
    #[ApiProperty]
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $stockQty = null;

    /**
     * Stock kept in the journal (E5b): once on, stockQty is the sum of the
     * warehouse levels and only StockLedger changes it (StockGuardListener).
     * Switching it on books the current stockQty as the opening balance into
     * the default warehouse; switching it off needs every level at zero.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $stockTracked = false;

    /**
     * Mindestbestand (E6): when available stock plus what is on order falls
     * below it, the reorder proposal suggests buying. Empty: never proposed.
     */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $reorderPoint = null;

    /** Usual quantity to buy once below the reorder point; empty = fill up to it. */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $reorderQuantity = null;

    /** Set by applyStockTotal() so the guard can tell the ledger from any other write. */
    private bool $stockWriteByLedger = false;

    /**
     * External identifiers keyed by source system, for reconciliation with several
     * systems at once: {"myfactory": "12345", "shopware": "SW-9"}.
     *
     * @var array<string, string>|null
     */
    #[ApiProperty]
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $externalIds = null;

    /** Timestamp of the last external reconciliation/sync. */
    #[ApiProperty]
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $syncedAt = null;

    /**
     * Free-text merge of the remaining source attributes that have no dedicated
     * column (manufacturer, weight + unit, tax class, customs tariff, matchcode, …).
     */
    #[ApiProperty]
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $attributesText = null;

    /**
     * Structured, facetable attributes as a source-agnostic key→value map,
     * e.g. {"Hersteller": "INTEWA", "Steuer": "19%", "Gewicht": "12.5 kg"}.
     * Powers the product facets (GET /v1/products/facets) and the ?attr[…] filter.
     * Keys are arbitrary — the facet UI discovers whatever is present.
     *
     * @var array<string, string>|null
     */
    #[ApiProperty]
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $attributes = null;

    /**
     * The attribute set: decides which attributes the product form shows and
     * which are required (erp-plan 2.7). Values live in the typed value tables
     * and are read and written through /v1/products/{id}/attribute_values.
     * Changing the set never deletes values — attributes outside the set are
     * shown as "not in set" and come back when the set includes them again.
     * A set in use cannot be deleted (ProductAttributeGuardListener, 409).
     * The database says SET NULL rather than RESTRICT so purging a whole
     * workspace — which cascades to products and sets at once — cannot trip
     * over the order; losing the assignment there loses no values.
     */
    #[ORM\ManyToOne(targetEntity: ProductAttributeSet::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ProductAttributeSet $attributeSet = null;

    /**
     * Unit of measure as UN/ECE Rec. 20 code (C62 piece, HUR hour, KGM kilogram,
     * MTR metre …) — copied into document lines, where ZUGFeRD needs it (E5a).
     */
    #[ApiProperty]
    #[ORM\Column(length: 8, options: ['default' => 'C62'])]
    #[Assert\Regex(pattern: '/^[A-Z0-9]{1,8}$/', message: 'Use a unit code such as C62 (piece) or HUR (hour).')]
    private string $unit = 'C62';

    /** GTIN/EAN (8, 12, 13 or 14 digits, check digit verified) — the key marketplaces match on. */
    #[ApiProperty]
    #[ORM\Column(length: 14, nullable: true)]
    private ?string $gtin = null;

    /** Tax code a new document line takes for this article; the line can still change it. */
    #[ApiProperty]
    #[ORM\ManyToOne(targetEntity: TaxCode::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TaxCode $taxCode = null;

    /**
     * Variant parent (erp-plan 2.7): a variant is a product of its own (own SKU,
     * GTIN, stock) that takes attribute values and price from its parent as long
     * as it has none of its own. Its axis values (colour, size …) are option
     * values of variant-axis attributes. One level only: a variant has no
     * variants. Separate from {@see self::$parent}, which sorts the catalogue
     * tree. Set only by the variant matrix (/v1/product_variants). A parent with
     * live variants cannot be deleted (ProductVariantGuardListener); SET NULL
     * only lets the trash purge remove parent and variants in any order.
     */
    #[ApiProperty(writable: false)]
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Product $variantParent = null;

    /** The newest released version — maintained by ProductCatalogService. */
    #[ApiProperty(writable: false)]
    #[ORM\ManyToOne(targetEntity: ProductVersion::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ProductVersion $latestVersion = null;

    /** @var Collection<int, ProductVersion> */
    #[ORM\OneToMany(mappedBy: 'product', targetEntity: ProductVersion::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['releaseDate' => \SortDirection::Descending])]
    private Collection $versions;

    public function __construct()
    {
        $this->versions = new ArrayCollection();
        $this->tags = new ArrayCollection();
        $this->children = new ArrayCollection();
    }

    public function getName(): string { return $this->name; }
    public function setName(string $n): self { $this->name = $n; return $this; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $s): self { $this->slug = strtolower(trim($s)); return $this; }

    public function getType(): ProductType { return $this->type; }
    public function setType(ProductType $t): self { $this->type = $t; return $this; }

    public function getStatus(): ProductStatus { return $this->status; }
    public function setStatus(ProductStatus $s): self { $this->status = $s; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $d): self { $this->description = $d; return $this; }

    public function getCategory(): ?string { return $this->category; }
    public function setCategory(?string $c): self { $this->category = $c; return $this; }

    public function getLatestVersion(): ?ProductVersion { return $this->latestVersion; }
    public function setLatestVersion(?ProductVersion $v): self { $this->latestVersion = $v; return $this; }

    /** @return Collection<int, ProductVersion> */
    public function getVersions(): Collection { return $this->versions; }

    public function addVersion(ProductVersion $v): self
    {
        if (!$this->versions->contains($v)) {
            $this->versions->add($v);
            $v->setProduct($this);
        }
        return $this;
    }

    public function isVersioned(): bool { return $this->type->isVersioned(); }
    /**
     * @return list<string>
     */
    public static function translatableFields(): array
    {
        return ['name', 'description'];
    }

    public function getParent(): ?self { return $this->parent; }
    public function setParent(?self $p): self { $this->parent = $p; return $this; }

    /** @return Collection<int, Product> */
    public function getChildren(): Collection { return $this->children; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): self { $this->position = $p; return $this; }

    public function isRoot(): bool { return $this->parent === null; }

    /** @return array<string, string>|null */
    public function getMarketingText(): ?array { return $this->marketingText; }
    /** @param array<string, string>|null $text */
    public function setMarketingText(?array $text): self { $this->marketingText = $text; return $this; }

    /** @return list<array{url: string, type: string, caption?: string}>|null */
    public function getMediaRefs(): ?array { return $this->mediaRefs; }
    /** @param list<array{url: string, type: string, caption?: string}>|null $refs */
    public function setMediaRefs(?array $refs): self { $this->mediaRefs = $refs; return $this; }

    public function getSku(): ?string { return $this->sku; }
    public function setSku(?string $sku): self { $this->sku = $sku; return $this; }

    public function getPriceCents(): ?int { return $this->priceCents; }
    public function setPriceCents(?int $cents): self { $this->priceCents = $cents; return $this; }

    public function getCurrency(): ?string { return $this->currency; }
    public function setCurrency(?string $c): self { $this->currency = $c !== null ? strtolower($c) : null; return $this; }

    public function getStockQty(): ?string { return $this->stockQty; }

    public function isStockTracked(): bool { return $this->stockTracked; }
    public function getReorderPoint(): ?string { return $this->reorderPoint; }
    public function setReorderPoint(?string $q): self { $q = $q === null ? null : str_replace(',', '.', trim($q)); $this->reorderPoint = $q === '' ? null : $q; return $this; }
    public function getReorderQuantity(): ?string { return $this->reorderQuantity; }
    public function setReorderQuantity(?string $q): self { $q = $q === null ? null : str_replace(',', '.', trim($q)); $this->reorderQuantity = $q === '' ? null : $q; return $this; }
    public function setStockTracked(bool $tracked): self { $this->stockTracked = $tracked; return $this; }

    /** @internal StockLedger only: the total over all warehouse levels. */
    public function applyStockTotal(string $total): void
    {
        $this->stockQty = $total;
        $this->stockWriteByLedger = true;
    }

    /** @internal StockGuardListener: whether the pending stockQty change came from the ledger (resets). */
    public function consumeLedgerStockWrite(): bool
    {
        $was = $this->stockWriteByLedger;
        $this->stockWriteByLedger = false;

        return $was;
    }

    /** Accepts numbers too (imports, old clients); stored normalised to four decimals. */
    public function setStockQty(string|int|float|null $q): self
    {
        if ($q === null || $q === '') {
            $this->stockQty = null;
            return $this;
        }
        if (\is_string($q) && !is_numeric($q)) {
            throw new \InvalidArgumentException(\sprintf('Stock quantity "%s" is not a number.', $q));
        }
        // Floats go through their shortest round-trip string ("0.1", not 0.1000000000000000055…).
        $this->stockQty = (string) \Brick\Math\BigDecimal::of(\is_float($q) ? var_export($q, true) : (string) $q)
            ->toScale(4, \Brick\Math\RoundingMode::HalfUp);

        return $this;
    }

    /** @return array<string, string>|null */
    public function getExternalIds(): ?array { return $this->externalIds; }
    /** @param array<string, string>|null $ids */
    public function setExternalIds(?array $ids): self { $this->externalIds = $ids ?: null; return $this; }

    /** Read a single system's external id, e.g. getExternalId('myfactory'). */
    public function getExternalId(string $system): ?string { return $this->externalIds[$system] ?? null; }

    /** Set/remove one system's external id, keeping the others intact. */
    public function setExternalId(string $system, ?string $id): self
    {
        $ids = $this->externalIds ?? [];
        if ($id === null || $id === '') {
            unset($ids[$system]);
        } else {
            $ids[$system] = $id;
        }
        $this->externalIds = $ids === [] ? null : $ids;
        return $this;
    }

    public function getSyncedAt(): ?\DateTimeImmutable { return $this->syncedAt; }
    public function setSyncedAt(?\DateTimeImmutable $t): self { $this->syncedAt = $t; return $this; }

    public function getAttributesText(): ?string { return $this->attributesText; }
    public function setAttributesText(?string $t): self { $this->attributesText = $t; return $this; }

    /** @return array<string, string>|null */
    public function getAttributeSet(): ?ProductAttributeSet { return $this->attributeSet; }

    public function setAttributeSet(?ProductAttributeSet $set): self { $this->attributeSet = $set; return $this; }

    #[Assert\Callback]
    public function validateAttributeSet(ExecutionContextInterface $context): void
    {
        // The set arrives as an IRI; a user in two workspaces could pick one of the other.
        if ($this->attributeSet !== null && isset($this->workspace) && $this->attributeSet->getWorkspace() !== $this->workspace) {
            $context->buildViolation('This attribute set belongs to another workspace.')->atPath('attributeSet')->addViolation();
        }
    }

    public function getUnit(): string { return $this->unit; }
    public function setUnit(string $u): self { $this->unit = strtoupper(trim($u)) ?: 'C62'; return $this; }

    public function getGtin(): ?string { return $this->gtin; }
    public function setGtin(?string $g): self
    {
        $g = $g !== null ? preg_replace('/[\s-]+/', '', $g) : null;
        $this->gtin = $g !== '' ? $g : null;

        return $this;
    }

    public function getTaxCode(): ?TaxCode { return $this->taxCode; }
    public function setTaxCode(?TaxCode $t): self { $this->taxCode = $t; return $this; }

    public function getVariantParent(): ?self { return $this->variantParent; }
    public function setVariantParent(?self $p): self { $this->variantParent = $p; return $this; }

    public function isVariant(): bool { return $this->variantParent !== null; }

    /** GS1 check digit: weights 3,1 from the right, over 8/12/13/14 digits. */
    public static function isValidGtin(string $gtin): bool
    {
        if (preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $gtin) !== 1) {
            return false;
        }
        $digits = array_reverse(str_split($gtin));
        $sum = 0;
        foreach (\array_slice($digits, 1) as $i => $d) {
            $sum += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === (int) $digits[0];
    }

    #[Assert\Callback]
    public function validateArticle(ExecutionContextInterface $context): void
    {
        if ($this->gtin !== null && !self::isValidGtin($this->gtin)) {
            $context->buildViolation('This is not a valid GTIN (8, 12, 13 or 14 digits with a correct check digit).')->atPath('gtin')->addViolation();
        }
        foreach (['reorderPoint' => $this->reorderPoint, 'reorderQuantity' => $this->reorderQuantity] as $path => $value) {
            if ($value !== null && (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $value) !== 1 || ($path === 'reorderQuantity' && BigDecimal::of($value)->isZero()))) {
                $context->buildViolation($path === 'reorderPoint' ? 'Enter zero or more, at most four decimals.' : 'Enter more than zero, at most four decimals.')->atPath($path)->addViolation();
            }
        }
        if (!isset($this->workspace)) {
            return;
        }
        if ($this->taxCode !== null && $this->taxCode->getWorkspace() !== $this->workspace) {
            $context->buildViolation('This tax code belongs to another workspace.')->atPath('taxCode')->addViolation();
        }
        if ($this->variantParent !== null) {
            if ($this->variantParent->getWorkspace() !== $this->workspace) {
                $context->buildViolation('This product belongs to another workspace.')->atPath('variantParent')->addViolation();
            } elseif ($this->variantParent === $this || $this->variantParent->getVariantParent() !== null) {
                $context->buildViolation('A variant cannot have variants of its own.')->atPath('variantParent')->addViolation();
            }
        }
    }

    public function getAttributes(): ?array { return $this->attributes; }
    /** @param array<string, string>|null $a */
    public function setAttributes(?array $a): self { $this->attributes = $a ?: null; return $this; }
}
