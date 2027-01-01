<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Why stock moved (erp-plan 2.5). The reason decides the sign a person may
 * enter and the capability needed: receipts, returns and transfers are daily
 * work (inventory.book); corrections and counts change stock without goods
 * moving and are kept for inventory.adjust.
 */
enum StockMovementReason: string
{
    /** Stock carried over when tracking started (module switched on, product tracked). */
    case Opening = 'opening';
    case Receipt = 'receipt';
    /** Booked out by a posted delivery note (E5c). */
    case Delivery = 'delivery';
    /** Goods back from a customer. */
    case Return = 'return';
    /** One leg of a move between warehouses; both legs share a transfer id. */
    case Transfer = 'transfer';
    case Adjustment = 'adjustment';
    /** Difference booked by a stocktake (E5d). */
    case Stocktake = 'stocktake';

    /** Reasons a person books by hand through POST /v1/stock_movements. */
    public static function manual(): array
    {
        return [self::Receipt, self::Return, self::Adjustment];
    }

    public function capability(): Capability
    {
        return match ($this) {
            self::Adjustment, self::Stocktake, self::Opening => Capability::InventoryAdjust,
            default => Capability::InventoryBook,
        };
    }

    /** Receipts and returns only add; the quantity is entered as a positive number. */
    public function onlyIncoming(): bool
    {
        return $this === self::Receipt || $this === self::Return;
    }
}
