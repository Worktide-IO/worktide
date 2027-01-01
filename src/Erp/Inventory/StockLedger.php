<?php

declare(strict_types=1);

namespace App\Erp\Inventory;

use App\Entity\DomainEventLog;
use App\Entity\Enum\StockMovementReason;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Erp\Sales\DocumentRuleException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The only way stock changes (erp-plan 2.5, E5b). Each call books a set of
 * movements atomically: the articles are locked (SELECT … FOR UPDATE, in id
 * order so two callers cannot deadlock), the levels read fresh from the
 * database, every booking checked, and only then journal, levels and the
 * article total (Product.stockQty, what shops and marketplaces read) are
 * written in one transaction.
 *
 * Stock may not go below zero: a booking that would is refused with the
 * level it found, so the person sees why. Opening balances are exempt —
 * they carry over whatever the data said before tracking began.
 *
 * Rule errors are thrown before anything is persisted and the transaction is
 * rolled back by hand rather than through wrapInTransaction, which would
 * close the EntityManager for the rest of the request.
 */
final class StockLedger
{
    public const int SCALE = 4;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * @param list<StockBooking> $bookings
     *
     * @return list<StockMovement>
     */
    public function book(array $bookings, ?User $user): array
    {
        if ($bookings === []) {
            return [];
        }
        foreach ($bookings as $b) {
            self::check($b);
        }

        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $products = [];
            foreach ($bookings as $b) {
                $products[$b->product->getId()->toRfc4122()] = $b->product;
            }
            ksort($products);
            foreach ($products as $product) {
                $conn->executeQuery('SELECT id FROM products WHERE id = ? FOR UPDATE', [$product->getId()->toBinary()]);
            }

            /** @var array<string, BigDecimal> $levels product|warehouse → level as booked so far */
            $levels = [];
            /** @var array<string, BigDecimal> $totals product → total over all warehouses */
            $totals = [];
            $planned = [];
            foreach ($bookings as $b) {
                $pid = $b->product->getId()->toRfc4122();
                $key = $pid.'|'.$b->warehouse->getId()->toRfc4122();
                $levels[$key] ??= $this->storedLevel($b->product, $b->warehouse);
                $totals[$pid] ??= $this->storedTotal($b->product);

                $after = $levels[$key]->plus($b->quantity);
                if ($after->isNegative() && $b->reason !== StockMovementReason::Opening) {
                    throw new DocumentRuleException('Only {available} of "{article}" are in stock at {warehouse}.', [
                        '{available}' => (string) $levels[$key]->strippedOfTrailingZeros(),
                        '{article}' => $b->product->getName(),
                        '{warehouse}' => $b->warehouse->getName(),
                    ]);
                }
                $levels[$key] = $after;
                $totals[$pid] = $totals[$pid]->plus($b->quantity);
                $planned[] = [$b, $after];
            }

            $movements = [];
            $levelRows = [];
            foreach ($planned as [$b, $after]) {
                // A transfer or a delivery note may hit the same level twice; the new row is not findable before the flush.
                $key = $b->product->getId()->toRfc4122().'|'.$b->warehouse->getId()->toRfc4122();
                $level = $levelRows[$key] ??= $this->levelEntity($b->product, $b->warehouse);
                $level->setQuantity(self::format($after));
                $movement = (new StockMovement($b->product, $b->warehouse, self::format($b->quantity), self::format($after), $b->reason, $b->bookedOn, $user))
                    ->setDocument($b->document)
                    ->setNote($b->note)
                    ->setTransferId($b->transferId)
                    ->setStocktake($b->stocktake);
                $this->em->persist($movement);
                $movements[] = $movement;
            }
            foreach ($products as $pid => $product) {
                $product->applyStockTotal(self::format($totals[$pid]));
            }
            $first = $bookings[0];
            $this->em->persist(new DomainEventLog(
                'stock.booked',
                'Product',
                \count($products) === 1 ? $first->product->getId() : null,
                $first->warehouse->getWorkspace(),
                $user,
                ['bookings' => array_map(static fn (StockMovement $m) => [
                    'product' => $m->getProduct()->getId()->toRfc4122(),
                    'warehouse' => $m->getWarehouse()->getCode(),
                    'quantity' => $m->getQuantity(),
                    'reason' => $m->getReason()->value,
                ], $movements)],
            ));
            $this->em->flush();
            $conn->commit();

            return $movements;
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            throw $e;
        }
    }

    /** Default warehouse of a workspace, or null while the inventory module was never on. */
    public function defaultWarehouse(Workspace $workspace): ?Warehouse
    {
        return $this->em->getRepository(Warehouse::class)->findOneBy(['workspace' => $workspace, 'isDefault' => true, 'active' => true]);
    }

    /** Normalised decimal string at the journal's scale. */
    public static function format(BigDecimal $q): string
    {
        return (string) $q->toScale(self::SCALE, RoundingMode::Unnecessary);
    }

    /** Parses a quantity as entered; null when it is not a number or finer than the journal keeps. */
    public static function parse(mixed $raw): ?BigDecimal
    {
        if (\is_int($raw)) {
            $raw = (string) $raw;
        } elseif (\is_float($raw)) {
            $raw = var_export($raw, true);
        }
        if (!\is_string($raw) || preg_match('/^-?\d{1,11}(\.\d{1,4})?$/', trim($raw)) !== 1) {
            return null;
        }

        return BigDecimal::of(trim($raw));
    }

    private static function check(StockBooking $b): void
    {
        if (!$b->product->isStockTracked()) {
            throw new DocumentRuleException('Stock is not tracked for "{article}".', ['{article}' => $b->product->getName()]);
        }
        if ($b->product->getWorkspace() !== $b->warehouse->getWorkspace()) {
            throw new DocumentRuleException('This warehouse belongs to another workspace.');
        }
        if (!$b->warehouse->isActive()) {
            throw new DocumentRuleException('The warehouse "{warehouse}" is switched off.', ['{warehouse}' => $b->warehouse->getName()]);
        }
        if ($b->quantity->isZero()) {
            throw new DocumentRuleException('Enter a quantity other than zero.');
        }
        if ($b->quantity->getScale() > self::SCALE) {
            throw new DocumentRuleException('Quantities have at most four decimal places.');
        }
    }

    private function storedLevel(Product $product, Warehouse $warehouse): BigDecimal
    {
        $q = $this->em->getConnection()->fetchOne(
            'SELECT quantity FROM stock_levels WHERE product_id = ? AND warehouse_id = ?',
            [$product->getId()->toBinary(), $warehouse->getId()->toBinary()],
        );

        return BigDecimal::of($q === false ? '0' : (string) $q);
    }

    private function storedTotal(Product $product): BigDecimal
    {
        $q = $this->em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(quantity), 0) FROM stock_levels WHERE product_id = ?',
            [$product->getId()->toBinary()],
        );

        return BigDecimal::of((string) $q);
    }

    private function levelEntity(Product $product, Warehouse $warehouse): StockLevel
    {
        $level = $this->em->getRepository(StockLevel::class)->findOneBy(['product' => $product, 'warehouse' => $warehouse]);
        if ($level === null) {
            $level = new StockLevel($product, $warehouse);
            $this->em->persist($level);
        }

        return $level;
    }
}
