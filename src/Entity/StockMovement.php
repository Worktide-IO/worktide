<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Uid\Uuid;

/**
 * One line of the stock journal (erp-plan 2.5, E5b). Append-only: a wrong
 * booking is corrected by a counter-booking, never edited or deleted, so the
 * journal always explains the level. Written by StockLedger only.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stock_movements')]
#[ORM\Index(name: 'stock_movement_product_idx', columns: ['product_id', 'created_at'])]
#[ORM\Index(name: 'stock_movement_transfer_idx', columns: ['transfer_id'])]
#[RequiresModule(WorkspaceModuleCode::Inventory)]
#[ApiResource(
    shortName: 'StockMovement',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'product' => new QueryParameter(filter: new UuidExactFilter()),
                'warehouse' => new QueryParameter(filter: new UuidExactFilter()),
                'document' => new QueryParameter(filter: new UuidExactFilter()),
                'reason' => new QueryParameter(filter: new ExactFilter()),
                'bookedOn' => new QueryParameter(filter: new DateFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['createdAt', 'bookedOn']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'DESC'],
)]
class StockMovement
{
    use EntityIdTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    /** Signed, in the article's unit: + into the warehouse, − out of it. */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4)]
    private string $quantity;

    /** Level of this article in this warehouse after the booking. */
    #[ORM\Column(type: 'decimal', precision: 15, scale: 4)]
    private string $levelAfter;

    #[ORM\Column(length: 20, enumType: StockMovementReason::class)]
    private StockMovementReason $reason;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $bookedOn;

    /** The delivery note or invoice that caused it. */
    #[ORM\ManyToOne(targetEntity: BusinessDocument::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?BusinessDocument $document = null;

    /** The stocktake whose difference it books (E5d). */
    #[ORM\ManyToOne(targetEntity: Stocktake::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    #[Ignore]
    private ?Stocktake $stocktake = null;

    /** Both legs of a transfer share it. */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $transferId = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $note = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Product $product,
        Warehouse $warehouse,
        string $quantity,
        string $levelAfter,
        StockMovementReason $reason,
        \DateTimeImmutable $bookedOn,
        ?User $createdBy,
    ) {
        $this->workspace = $warehouse->getWorkspace();
        $this->product = $product;
        $this->warehouse = $warehouse;
        $this->quantity = $quantity;
        $this->levelAfter = $levelAfter;
        $this->reason = $reason;
        $this->bookedOn = $bookedOn;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getProduct(): Product { return $this->product; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getQuantity(): string { return $this->quantity; }
    public function getLevelAfter(): string { return $this->levelAfter; }
    public function getReason(): StockMovementReason { return $this->reason; }
    public function getBookedOn(): \DateTimeImmutable { return $this->bookedOn; }
    public function getDocument(): ?BusinessDocument { return $this->document; }
    public function setDocument(?BusinessDocument $d): self { $this->document = $d; return $this; }
    #[Ignore]
    public function getStocktake(): ?Stocktake { return $this->stocktake; }
    /** Stocktakes are no API resource; lists link them by id. */
    public function getStocktakeId(): ?string { return $this->stocktake?->getId()->toRfc4122(); }
    public function setStocktake(?Stocktake $s): self { $this->stocktake = $s; return $this; }
    public function getTransferId(): ?Uuid { return $this->transferId; }
    public function setTransferId(?Uuid $id): self { $this->transferId = $id; return $this; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $n): self { $this->note = $n; return $this; }
    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
