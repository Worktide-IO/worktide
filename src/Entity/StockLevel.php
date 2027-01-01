<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\RangeFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stock of one article in one warehouse (erp-plan 2.5, E5b): the sum of its
 * movements, kept by StockLedger in the same transaction as each booking so
 * lists and the marketplace sync need not add up the journal. Read-only.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stock_levels')]
#[ORM\UniqueConstraint(name: 'stock_level_product_warehouse_uniq', columns: ['product_id', 'warehouse_id'])]
#[RequiresModule(WorkspaceModuleCode::Inventory)]
#[ApiResource(
    shortName: 'StockLevel',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'product' => new QueryParameter(filter: new UuidExactFilter()),
                'warehouse' => new QueryParameter(filter: new UuidExactFilter()),
                'quantity' => new QueryParameter(filter: new RangeFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
    ],
    paginationEnabled: false,
)]
class StockLevel
{
    use EntityIdTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    #[ORM\Column(type: 'decimal', precision: 15, scale: 4)]
    private string $quantity = '0';

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Product $product, Warehouse $warehouse)
    {
        $this->workspace = $warehouse->getWorkspace();
        $this->product = $product;
        $this->warehouse = $warehouse;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getProduct(): Product { return $this->product; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getQuantity(): string { return $this->quantity; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** Only StockLedger moves stock. */
    public function setQuantity(string $quantity): void
    {
        $this->quantity = $quantity;
        $this->updatedAt = new \DateTimeImmutable();
    }
}
