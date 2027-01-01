<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiProperty;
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
 * One price of a price list: an article from a minimum quantity on
 * ("ab 10 Stück 8,50 €"). Net, in minor units of the list's currency. An
 * entry for a variant parent applies to all its variants that have no entry
 * of their own.
 *
 * Entries can be deleted: documents copy the price into their lines, so no
 * document depends on an entry.
 */
#[ORM\Entity]
#[ORM\Table(name: 'price_list_entries')]
#[ORM\UniqueConstraint(name: 'price_list_entry_uniq', columns: ['price_list_id', 'product_id', 'min_quantity'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales)]
#[UniqueEntity(fields: ['priceList', 'product', 'minQuantity'], message: 'This article already has a price from this quantity in the list.')]
#[ApiResource(
    shortName: 'PriceListEntry',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'priceList' => new QueryParameter(filter: new UuidExactFilter()),
                'product' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('catalog.manage', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('catalog.manage', object.getWorkspace())",
            securityPostDenormalize: "is_granted('catalog.manage', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('catalog.manage', object.getWorkspace())"),
    ],
    order: ['minQuantity' => 'ASC'],
    paginationItemsPerPage: 200,
)]
class PriceListEntry
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: PriceList::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?PriceList $priceList = null;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Product $product = null;

    /** From this quantity on, in the article's unit; exact decimal. */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4)]
    private string $minQuantity = '1';

    #[ORM\Column(type: 'integer')]
    #[Assert\PositiveOrZero]
    private int $priceMinor = 0;

    /** The workspace follows the list, so a client cannot place the entry elsewhere. */
    #[ORM\PrePersist]
    public function syncWorkspace(): void
    {
        if ($this->priceList !== null) {
            $this->setWorkspace($this->priceList->getWorkspace());
        }
    }

    #[Assert\Callback]
    public function validateEntry(ExecutionContextInterface $context): void
    {
        try {
            if (BigDecimal::of($this->minQuantity)->isNegativeOrZero()) {
                $context->buildViolation('The minimum quantity must be greater than zero.')->atPath('minQuantity')->addViolation();
            }
        } catch (\Throwable) {
            $context->buildViolation('The minimum quantity must be greater than zero.')->atPath('minQuantity')->addViolation();
        }
        if ($this->priceList !== null && $this->product !== null && $this->product->getWorkspace() !== $this->priceList->getWorkspace()) {
            $context->buildViolation('This product belongs to another workspace.')->atPath('product')->addViolation();
        }
    }

    public function getPriceList(): ?PriceList { return $this->priceList; }
    public function setPriceList(?PriceList $l): self { $this->priceList = $l; if ($l !== null) { $this->setWorkspace($l->getWorkspace()); } return $this; }
    public function getProduct(): ?Product { return $this->product; }
    public function setProduct(?Product $p): self { $this->product = $p; return $this; }
    #[ApiProperty]
    public function getMinQuantity(): string { return rtrim(rtrim($this->minQuantity, '0'), '.') ?: '0'; }
    public function setMinQuantity(string|int|float $q): self { $this->minQuantity = (string) $q; return $this; }
    public function getPriceMinor(): int { return $this->priceMinor; }
    public function setPriceMinor(int $p): self { $this->priceMinor = $p; return $this; }
}
