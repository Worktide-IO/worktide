<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * One article of a stocktake (E5d): expected is the journal's level when the
 * count started (for the record), counted what people found — empty until
 * counted — and booked the difference posting wrote to the journal.
 */
#[ORM\Entity]
#[ORM\Table(name: 'stocktake_lines')]
#[ORM\UniqueConstraint(name: 'stocktake_line_product_uniq', columns: ['stocktake_id', 'product_id'])]
class StocktakeLine
{
    use EntityIdTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Stocktake::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Stocktake $stocktake;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\Column(type: 'decimal', precision: 15, scale: 4)]
    private string $expected;

    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $counted = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $countedBy = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $countedAt = null;

    #[ORM\Column(type: 'decimal', precision: 15, scale: 4, nullable: true)]
    private ?string $booked = null;

    public function __construct(Stocktake $stocktake, Product $product, string $expected)
    {
        $this->workspace = $stocktake->getWorkspace();
        $this->stocktake = $stocktake;
        $this->product = $product;
        $this->expected = $expected;
    }

    public function getStocktake(): Stocktake { return $this->stocktake; }
    public function getProduct(): Product { return $this->product; }
    public function getExpected(): string { return $this->expected; }
    public function getCounted(): ?string { return $this->counted; }
    public function getCountedBy(): ?User { return $this->countedBy; }
    public function getCountedAt(): ?\DateTimeImmutable { return $this->countedAt; }
    public function getBooked(): ?string { return $this->booked; }

    public function count(?string $counted, ?User $by): void
    {
        $this->counted = $counted;
        $this->countedBy = $counted === null ? null : $by;
        $this->countedAt = $counted === null ? null : new \DateTimeImmutable();
    }

    public function markBooked(string $difference): void
    {
        $this->booked = $difference;
    }
}
