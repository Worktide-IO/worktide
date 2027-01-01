<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Brick\Math\BigDecimal;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * How an article is bought from one supplier (erp-plan 2.1, E6a): the
 * supplier's article number, purchase price, the smallest quantity and the
 * pack size it sells, and how many days delivery takes. Purchase orders
 * and the reorder proposal take their lines from here; the preferred one
 * is the supplier the proposal orders from.
 *
 * The supplier is a partner marked as vendor. At most one preferred per
 * article: marking one unmarks the others (SupplierProductPreferredListener).
 */
#[ORM\Entity]
#[ORM\Table(name: 'supplier_products')]
#[ORM\UniqueConstraint(name: 'supplier_product_uniq', columns: ['product_id', 'supplier_id'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Purchasing)]
#[UniqueEntity(fields: ['product', 'supplier'], message: 'This supplier is already listed for the article.', errorPath: 'supplier')]
#[ApiResource(
    shortName: 'SupplierProduct',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'product' => new QueryParameter(filter: new UuidExactFilter()),
                'supplier' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('purchasing.create', object.getWorkspace()) and is_granted('module:purchasing', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('purchasing.create', object.getWorkspace())",
            securityPostDenormalize: "is_granted('purchasing.create', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('purchasing.create', object.getWorkspace())"),
    ],
    order: ['preferred' => 'DESC', 'createdAt' => 'ASC'],
    paginationItemsPerPage: 200,
)]
class SupplierProduct
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Product $product = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'Choose a supplier.')]
    private ?Customer $supplier = null;

    /** The supplier's own article number, printed on purchase orders. */
    #[ORM\Column(length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    private ?string $supplierSku = null;

    /** Net purchase price per article unit, in the currency below. */
    #[ORM\Column(type: 'decimal', precision: 19, scale: 4, nullable: true)]
    private ?string $purchasePriceNet = null;

    #[ORM\Column(length: 3)]
    #[Assert\Currency]
    private string $currency = 'EUR';

    /** The supplier sells no less than this. */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $minOrderQuantity = null;

    /** The supplier sells in multiples of this (carton of 12). */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $packSize = null;

    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Assert\Range(min: 0, max: 365)]
    private ?int $leadTimeDays = null;

    #[ORM\Column(type: 'boolean')]
    private bool $preferred = false;

    /** The workspace follows the article, so a client cannot place the entry elsewhere. */
    #[ORM\PrePersist]
    public function syncWorkspace(): void
    {
        if ($this->product !== null) {
            $this->setWorkspace($this->product->getWorkspace());
        }
    }

    #[Assert\Callback]
    public function validateEntry(ExecutionContextInterface $context): void
    {
        $ws = $this->product?->getWorkspace();
        if ($this->supplier !== null && $ws !== null) {
            if ($this->supplier->getWorkspace() !== $ws) {
                $context->buildViolation('This supplier belongs to another workspace.')->atPath('supplier')->addViolation();
            } elseif (!$this->supplier->isVendor()) {
                $context->buildViolation('Mark the partner as supplier first.')->atPath('supplier')->addViolation();
            }
        }
        foreach (['purchasePriceNet' => [$this->purchasePriceNet, true], 'minOrderQuantity' => [$this->minOrderQuantity, false], 'packSize' => [$this->packSize, false]] as $path => [$value, $zeroOk]) {
            if ($value === null) {
                continue;
            }
            $ok = preg_match('/^\d{1,13}(\.\d{1,4})?$/', $value) === 1 && ($zeroOk || BigDecimal::of($value)->isPositive());
            if (!$ok) {
                $context->buildViolation($zeroOk ? 'Enter zero or more, at most four decimals.' : 'Enter more than zero, at most four decimals.')->atPath($path)->addViolation();
            }
        }
    }

    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $p): self { $this->product = $p; if ($p !== null) { $this->setWorkspace($p->getWorkspace()); } return $this; }
    public function getSupplier(): ?Customer { return $this->supplier; }
    public function setSupplier(?Customer $c): self { $this->supplier = $c; return $this; }
    public function getSupplierSku(): ?string { return $this->supplierSku; }
    public function setSupplierSku(?string $s): self { $s = $s === null ? null : trim($s); $this->supplierSku = $s === '' ? null : $s; return $this; }
    public function getPurchasePriceNet(): ?string { return $this->purchasePriceNet; }
    public function setPurchasePriceNet(?string $p): self { $this->purchasePriceNet = self::decimal($p); return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $c): self { $this->currency = strtoupper($c); return $this; }
    public function getMinOrderQuantity(): ?string { return $this->minOrderQuantity; }
    public function setMinOrderQuantity(?string $q): self { $this->minOrderQuantity = self::decimal($q); return $this; }
    public function getPackSize(): ?string { return $this->packSize; }
    public function setPackSize(?string $q): self { $this->packSize = self::decimal($q); return $this; }
    public function getLeadTimeDays(): ?int { return $this->leadTimeDays; }
    public function setLeadTimeDays(?int $d): self { $this->leadTimeDays = $d; return $this; }
    public function isPreferred(): bool { return $this->preferred; }
    public function setPreferred(bool $p): self { $this->preferred = $p; return $this; }

    /** "12,50" and " 3 " arrive from forms; blank is empty. */
    private static function decimal(?string $v): ?string
    {
        $v = $v === null ? null : str_replace(',', '.', trim($v));

        return $v === '' ? null : $v;
    }
}
