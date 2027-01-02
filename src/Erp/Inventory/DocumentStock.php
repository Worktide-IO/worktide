<?php

declare(strict_types=1);

namespace App\Erp\Inventory;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Product;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Erp\Sales\DocumentRuleException;
use App\Module\ModuleRegistry;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Stock and sales documents (erp-plan 2.5, E5c).
 *
 * Going out: a document that hands over goods books its tracked articles
 * out of its warehouse when posted — delivery notes, and invoices for goods
 * no delivery note moved (direct sale, order invoiced without one); see
 * bookings() for how both on one order count once. Cancelling it books back
 * what it changed.
 *
 * Reserved: what posted orders still owe — per order line, ordered minus
 * the larger of delivered and invoiced (the same goods are usually both). Derived from the
 * documents each time, so it cannot drift from them; available = stock −
 * reserved. Orders do not need stock to be posted (back orders are normal),
 * deliveries do: stock never goes below zero.
 *
 * Coming in (E6b): a posted goods receipt books its tracked lines into its
 * warehouse; cancelling it takes out what it brought, if still there. On
 * order: what posted purchase orders still expect — ordered minus received.
 *
 * Checks run before the caller's transaction (assert*), bookings inside it
 * (book, reverse): a refusal inside would close the entity manager.
 */
final class DocumentStock
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ModuleRegistry $modules,
        private readonly StockLedger $ledger,
    ) {}

    /** @throws DocumentRuleException */
    public function assertPostable(BusinessDocument $document): void
    {
        $this->assertBookable($this->outgoing($document));
    }

    /** @throws DocumentRuleException */
    public function book(BusinessDocument $document, ?User $by): void
    {
        $this->ledger->book($this->outgoing($document), $by);
    }

    /** @throws DocumentRuleException */
    public function assertReversible(BusinessDocument $document): void
    {
        $this->assertBookable($this->reversal($document));
    }

    /** @throws DocumentRuleException */
    public function reverse(BusinessDocument $document, ?User $by): void
    {
        $this->ledger->book($this->reversal($document), $by);
    }

    /**
     * Reserved quantity per product (binary id → decimal string), for the
     * given products only.
     *
     * @param list<string> $productIds binary uuids
     *
     * @return array<string, string>
     */
    public function reserved(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT l.product_id, SUM(GREATEST(l.quantity - GREATEST(
                    COALESCE((SELECT SUM(t.quantity) FROM business_document_lines t JOIN business_documents td ON td.id = t.document_id
                               WHERE t.source_line_id = l.id AND td.status = 'posted' AND td.type = 'delivery_note'), 0),
                    COALESCE((SELECT SUM(t.quantity) FROM business_document_lines t JOIN business_documents td ON td.id = t.document_id
                               WHERE t.source_line_id = l.id AND td.status = 'posted' AND td.type = 'invoice'), 0)
                ), 0)) AS reserved
               FROM business_document_lines l
               JOIN business_documents d ON d.id = l.document_id
              WHERE d.type = 'order' AND d.status = 'posted' AND l.line_type = 'item' AND l.product_id IN (?)
              GROUP BY l.product_id",
            [$productIds],
            [ArrayParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['product_id']] = StockLedger::format(BigDecimal::of((string) $r['reserved']));
        }

        return $out;
    }

    /**
     * Quantity on order per product (binary id → decimal string): per line
     * of a posted, not closed purchase order, ordered minus what posted goods
     * receipts took from it, never below zero (over-delivery does not count
     * twice).
     *
     * @param list<string> $productIds binary uuids
     *
     * @return array<string, string>
     */
    public function onOrder(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT l.product_id, SUM(GREATEST(l.quantity -
                    COALESCE((SELECT SUM(t.quantity) FROM business_document_lines t JOIN business_documents td ON td.id = t.document_id
                               WHERE t.source_line_id = l.id AND td.status = 'posted' AND td.type = 'goods_receipt'), 0), 0)) AS on_order
               FROM business_document_lines l
               JOIN business_documents d ON d.id = l.document_id
              WHERE d.type = 'purchase_order' AND d.status = 'posted' AND d.closed_at IS NULL AND l.line_type = 'item' AND l.product_id IN (?)
              GROUP BY l.product_id",
            [$productIds],
            [ArrayParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['product_id']] = StockLedger::format(BigDecimal::of((string) $r['on_order']));
        }

        return $out;
    }

    /** @return list<StockBooking> what posting the document books */
    private function outgoing(BusinessDocument $document): array
    {
        return $this->bookings($document, reverse: false);
    }

    /** @return list<StockBooking> what cancelling it books back */
    private function reversal(BusinessDocument $document): array
    {
        return $this->bookings($document, reverse: true);
    }

    /**
     * Per tracked item line, what leaves (posting) or comes back (reverse):
     *
     *  - a line that came from an order line moves the change it makes to
     *    max(delivered, invoiced) of that order line — so delivery note and
     *    invoice of the same order never book the goods twice, in either
     *    order, partial or not;
     *  - an invoice line that came from a delivery note moves nothing (the
     *    delivery note did);
     *  - any other line (direct delivery note or invoice, invoice from a
     *    quote) moves its own quantity.
     *
     * Back comes only what the journal took: for direct lines what this
     * document booked out, for order lines at most what the documents of
     * that order booked out (the one that booked may be cancelled already,
     * the goods then left with this one). A document posted before stock was
     * tracked therefore gives nothing back that never left the journal.
     *
     * @return list<StockBooking>
     */
    private function bookings(BusinessDocument $document, bool $reverse): array
    {
        $type = $document->getType();
        if ($type === BusinessDocumentType::GoodsReceipt) {
            return $this->modules->isEnabled($document->getWorkspace(), WorkspaceModuleCode::Inventory)
                ? $this->receipts($document, $reverse)
                : [];
        }
        if (!\in_array($type, [BusinessDocumentType::DeliveryNote, BusinessDocumentType::Invoice], true)
            || !$this->modules->isEnabled($document->getWorkspace(), WorkspaceModuleCode::Inventory)) {
            return [];
        }

        /** @var array<string, array{0: Product, 1: BigDecimal}> $direct product id → quantity */
        $direct = [];
        /** @var array<string, array{0: BusinessDocumentLine, 1: BigDecimal}> $fromOrder order line id → quantity */
        $fromOrder = [];
        foreach ($document->getLines() as $line) {
            \assert($line instanceof BusinessDocumentLine);
            $product = $line->getProduct();
            if (!$line->isItem() || $product === null || !$product->isStockTracked()) {
                continue;
            }
            $q = BigDecimal::of($line->getQuantity());
            $sourceType = $line->getSourceLine()?->getDocument()?->getType();
            if ($type === BusinessDocumentType::Invoice && $sourceType === BusinessDocumentType::DeliveryNote) {
                continue;
            }
            if ($sourceType === BusinessDocumentType::Order) {
                $key = $line->getSourceLine()->getId()->toRfc4122();
                $fromOrder[$key] ??= [$line->getSourceLine(), BigDecimal::zero()];
                $fromOrder[$key][1] = $fromOrder[$key][1]->plus($q);
            } else {
                $key = $product->getId()->toRfc4122();
                $direct[$key] ??= [$product, BigDecimal::zero()];
                $direct[$key][1] = $direct[$key][1]->plus($q);
            }
        }

        /** @var array<string, array{0: Product, 1: BigDecimal}> $out product id → quantity leaving (posting) or coming back (reverse) */
        $out = [];
        foreach ($direct as $key => [$product, $q]) {
            if ($reverse) {
                $q = BigDecimal::min($q, $this->bookedOut($product, $document, null));
            }
            $out[$key] = [$product, $q];
        }
        if ($fromOrder !== []) {
            $others = $this->fulfilled(array_map(static fn (array $g) => $g[0]->getId()->toBinary(), array_values($fromOrder)), $document);
            /** @var array<string, array{0: Product, 1: BusinessDocument, 2: BigDecimal}> $perOrder */
            $perOrder = [];
            foreach ($fromOrder as $key => [$orderLine, $q]) {
                $delivered = $others[$key]['delivery_note'] ?? BigDecimal::zero();
                $invoiced = $others[$key]['invoice'] ?? BigDecimal::zero();
                $without = BigDecimal::max($delivered, $invoiced);
                $with = $type === BusinessDocumentType::DeliveryNote
                    ? BigDecimal::max($delivered->plus($q), $invoiced)
                    : BigDecimal::max($delivered, $invoiced->plus($q));
                $product = $orderLine->getProduct() ?? throw new \LogicException('Order line without product.');
                $order = $orderLine->getDocument();
                $pk = $product->getId()->toRfc4122().'|'.$order->getId()->toRfc4122();
                $perOrder[$pk] ??= [$product, $order, BigDecimal::zero()];
                $perOrder[$pk][2] = $perOrder[$pk][2]->plus($with->minus($without));
            }
            foreach ($perOrder as [$product, $order, $q]) {
                if ($reverse) {
                    $q = BigDecimal::min($q, $this->bookedOut($product, null, $order));
                }
                $key = $product->getId()->toRfc4122();
                $out[$key] = [$product, ($out[$key][1] ?? BigDecimal::zero())->plus($q)];
            }
        }

        $warehouse = null;
        $bookings = [];
        $day = $reverse ? new \DateTimeImmutable('today') : ($document->getServiceDate() ?? $document->getDocumentDate());
        foreach ($out as [$product, $q]) {
            if (!$q->isPositive()) {
                continue;
            }
            $warehouse ??= $this->warehouseFor($document, $reverse)
                ?? throw new DocumentRuleException('Choose a warehouse.');
            $bookings[] = new StockBooking($product, $warehouse, $reverse ? $q : $q->negated(), StockMovementReason::Delivery, $day, $document, $reverse ? 'Storno' : null);
        }

        return $bookings;
    }

    /**
     * A goods receipt brings in each tracked line's quantity; its
     * cancellation takes out what it booked in (nothing for a receipt posted
     * before stock was tracked), from the warehouse it went into.
     *
     * @return list<StockBooking>
     */
    private function receipts(BusinessDocument $document, bool $reverse): array
    {
        /** @var array<string, array{0: Product, 1: BigDecimal}> $in */
        $in = [];
        foreach ($document->getLines() as $line) {
            \assert($line instanceof BusinessDocumentLine);
            $product = $line->getProduct();
            if (!$line->isItem() || $product === null || !$product->isStockTracked()) {
                continue;
            }
            $key = $product->getId()->toRfc4122();
            $in[$key] ??= [$product, BigDecimal::zero()];
            $in[$key][1] = $in[$key][1]->plus($line->getQuantity());
        }

        $warehouse = null;
        $bookings = [];
        $day = $reverse ? new \DateTimeImmutable('today') : ($document->getServiceDate() ?? $document->getDocumentDate());
        foreach ($in as [$product, $q]) {
            if ($reverse) {
                $booked = $this->em->getConnection()->fetchOne(
                    "SELECT SUM(quantity) FROM stock_movements WHERE product_id = ? AND document_id = ? AND reason = 'receipt'",
                    [$product->getId()->toBinary(), $document->getId()->toBinary()],
                );
                $q = BigDecimal::min($q, BigDecimal::of($booked === null || $booked === false ? '0' : (string) $booked));
            }
            if (!$q->isPositive()) {
                continue;
            }
            $warehouse ??= $this->warehouseFor($document, $reverse, StockMovementReason::Receipt)
                ?? throw new DocumentRuleException('Choose a warehouse.');
            $bookings[] = new StockBooking($product, $warehouse, $reverse ? $q->negated() : $q, StockMovementReason::Receipt, $day, $document, $reverse ? 'Storno' : null);
        }

        return $bookings;
    }

    /**
     * Net quantity of the article the journal booked out for one document,
     * or for all documents that took from an order's lines.
     */
    private function bookedOut(Product $product, ?BusinessDocument $document, ?BusinessDocument $order): BigDecimal
    {
        $conn = $this->em->getConnection();
        $sum = $document !== null
            ? $conn->fetchOne(
                "SELECT -SUM(quantity) FROM stock_movements WHERE product_id = ? AND document_id = ? AND reason = 'delivery'",
                [$product->getId()->toBinary(), $document->getId()->toBinary()],
            )
            : $conn->fetchOne(
                "SELECT -SUM(m.quantity) FROM stock_movements m
                  WHERE m.product_id = ? AND m.reason = 'delivery' AND m.document_id IN (
                        SELECT t.document_id FROM business_document_lines t
                          JOIN business_document_lines s ON s.id = t.source_line_id
                         WHERE s.document_id = ?)",
                [$product->getId()->toBinary(), $order?->getId()->toBinary()],
            );

        return BigDecimal::max(BigDecimal::zero(), BigDecimal::of($sum === null || $sum === false ? '0' : (string) $sum));
    }

    /**
     * Posting: the document's warehouse, else the default. Reverse: where
     * this document booked, so goods return where they left (or leave where
     * they came in).
     */
    private function warehouseFor(BusinessDocument $document, bool $reverse, StockMovementReason $reason = StockMovementReason::Delivery): ?Warehouse
    {
        if ($reverse) {
            $last = $this->em->getRepository(StockMovement::class)->findOneBy(['document' => $document, 'reason' => $reason], ['createdAt' => 'DESC']);
            if ($last !== null) {
                return $last->getWarehouse();
            }
        }

        return $document->getWarehouse() ?? $this->ledger->defaultWarehouse($document->getWorkspace());
    }

    /**
     * Delivered and invoiced quantity per order line, over posted documents
     * other than the given one.
     *
     * @param list<string> $orderLineIds binary uuids
     *
     * @return array<string, array<string, BigDecimal>> order line id → document type → quantity
     */
    private function fulfilled(array $orderLineIds, BusinessDocument $except): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT t.source_line_id, td.type, SUM(t.quantity) AS qty
               FROM business_document_lines t JOIN business_documents td ON td.id = t.document_id
              WHERE t.source_line_id IN (?) AND td.status = 'posted' AND td.type IN ('delivery_note', 'invoice') AND td.id <> ?
              GROUP BY t.source_line_id, td.type",
            [$orderLineIds, $except->getId()->toBinary()],
            [ArrayParameterType::BINARY, \Doctrine\DBAL\ParameterType::BINARY],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[Uuid::fromBinary($r['source_line_id'])->toRfc4122()][$r['type']] = BigDecimal::of((string) $r['qty']);
        }

        return $out;
    }

    /**
     * The checks StockLedger makes, without locking: enough to refuse before
     * the transaction in all but a race, which the ledger still catches.
     *
     * @param list<StockBooking> $bookings
     *
     * @throws DocumentRuleException
     */
    private function assertBookable(array $bookings): void
    {
        $needed = [];
        foreach ($bookings as $b) {
            if (!$b->product->isStockTracked()) {
                throw new DocumentRuleException('Stock is not tracked for "{article}".', ['{article}' => $b->product->getName()]);
            }
            if (!$b->warehouse->isActive()) {
                throw new DocumentRuleException('The warehouse "{warehouse}" is switched off.', ['{warehouse}' => $b->warehouse->getName()]);
            }
            $key = $b->product->getId()->toRfc4122().'|'.$b->warehouse->getId()->toRfc4122();
            $needed[$key] ??= [$b, BigDecimal::zero()];
            $needed[$key][1] = $needed[$key][1]->plus($b->quantity);
        }
        foreach ($needed as [$b, $delta]) {
            if (!$delta->isNegative()) {
                continue;
            }
            $stored = $this->em->getConnection()->fetchOne(
                'SELECT quantity FROM stock_levels WHERE product_id = ? AND warehouse_id = ?',
                [$b->product->getId()->toBinary(), $b->warehouse->getId()->toBinary()],
            );
            $level = BigDecimal::of($stored === false ? '0' : (string) $stored);
            if ($level->plus($delta)->isNegative()) {
                throw new DocumentRuleException('Only {available} of "{article}" are in stock at {warehouse}.', [
                    '{available}' => (string) $level->strippedOfTrailingZeros(),
                    '{article}' => $b->product->getName(),
                    '{warehouse}' => $b->warehouse->getName(),
                ]);
            }
        }
    }
}
