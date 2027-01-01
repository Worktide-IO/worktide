<?php

declare(strict_types=1);

namespace App\Erp\Inventory;

use App\Entity\BusinessDocument;
use App\Entity\Enum\StockMovementReason;
use App\Entity\Product;
use App\Entity\Stocktake;
use App\Entity\Warehouse;
use Brick\Math\BigDecimal;
use Symfony\Component\Uid\Uuid;

/** One booking handed to StockLedger: signed quantity into (+) or out of (−) a warehouse. */
final readonly class StockBooking
{
    public function __construct(
        public Product $product,
        public Warehouse $warehouse,
        public BigDecimal $quantity,
        public StockMovementReason $reason,
        public \DateTimeImmutable $bookedOn,
        public ?BusinessDocument $document = null,
        public ?string $note = null,
        public ?Uuid $transferId = null,
        public ?Stocktake $stocktake = null,
    ) {}
}
