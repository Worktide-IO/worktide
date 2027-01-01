<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * A stock count of one warehouse (erp-plan 2.5, E5d). Started as a draft
 * with one line per tracked article and what the journal expected at that
 * moment; people enter what they counted; posting books each difference
 * (counted − stock at posting) as a stocktake movement and freezes it.
 *
 * Read and written through StocktakeController only; one draft per
 * warehouse at a time, so two counts cannot book the same shelf twice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stocktakes')]
#[ORM\Index(name: 'stocktake_ws_status_idx', columns: ['workspace_id', 'status'])]
class Stocktake
{
    use EntityIdTrait;
    use WorkspaceScopedTrait;

    public const string DRAFT = 'draft';
    public const string POSTED = 'posted';

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    #[ORM\Column(length: 10)]
    private string $status = self::DRAFT;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $note = null;

    /** The counting day; the booking day of the differences. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $countedOn = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $postedBy = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $postedAt = null;

    public function __construct(Warehouse $warehouse, ?User $createdBy)
    {
        $this->workspace = $warehouse->getWorkspace();
        $this->warehouse = $warehouse;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getStatus(): string { return $this->status; }
    public function isDraft(): bool { return $this->status === self::DRAFT; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $n): self { $this->note = $n; return $this; }
    public function getCountedOn(): ?\DateTimeImmutable { return $this->countedOn; }
    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getPostedBy(): ?User { return $this->postedBy; }
    public function getPostedAt(): ?\DateTimeImmutable { return $this->postedAt; }

    public function markPosted(\DateTimeImmutable $countedOn, ?User $by): void
    {
        $this->status = self::POSTED;
        $this->countedOn = $countedOn;
        $this->postedBy = $by;
        $this->postedAt = new \DateTimeImmutable();
    }
}
