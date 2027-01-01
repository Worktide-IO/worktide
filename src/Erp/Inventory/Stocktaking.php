<?php

declare(strict_types=1);

namespace App\Erp\Inventory;

use App\Entity\Enum\StockMovementReason;
use App\Entity\Product;
use App\Entity\Stocktake;
use App\Entity\StocktakeLine;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Erp\Sales\DocumentRuleException;
use App\Entity\DomainEventLog;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stocktakes (erp-plan 2.5, E5d): start, count, post, discard.
 *
 * The count is the truth at posting: each difference is counted − stock at
 * that moment, so bookings made while people counted are absorbed rather
 * than booked twice. The list shows where stock moved since the start, so
 * those articles can be counted again.
 */
final class Stocktaking
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StockLedger $ledger,
    ) {}

    /** @throws DocumentRuleException */
    public function start(Warehouse $warehouse, ?User $by, ?string $note): Stocktake
    {
        if (!$warehouse->isActive()) {
            throw new DocumentRuleException('The warehouse "{warehouse}" is switched off.', ['{warehouse}' => $warehouse->getName()]);
        }
        if ($this->em->getRepository(Stocktake::class)->findOneBy(['warehouse' => $warehouse, 'status' => Stocktake::DRAFT]) !== null) {
            throw new DocumentRuleException('A stocktake of this warehouse is already open.', conflict: true);
        }
        $stocktake = (new Stocktake($warehouse, $by))->setNote($note);
        $this->em->persist($stocktake);
        $this->addMissingLines($stocktake);
        $this->em->persist(new DomainEventLog('stocktake.started', 'Stocktake', $stocktake->getId(), $warehouse->getWorkspace(), $by, ['warehouse' => $warehouse->getId()->toRfc4122()]));
        $this->em->flush();

        return $stocktake;
    }

    /**
     * Articles tracked since the count started get their line.
     *
     * @return int lines added
     *
     * @throws DocumentRuleException
     */
    public function refresh(Stocktake $stocktake): int
    {
        self::assertDraft($stocktake);
        $added = $this->addMissingLines($stocktake);
        $this->em->flush();

        return $added;
    }

    /** @throws DocumentRuleException */
    public function count(StocktakeLine $line, ?string $raw, ?User $by): void
    {
        self::assertDraft($line->getStocktake());
        if ($raw === null || $raw === '') {
            $line->count(null, $by);
        } else {
            $q = StockLedger::parse($raw);
            if ($q === null || $q->isNegative()) {
                throw new DocumentRuleException('Enter what you counted: zero or more, at most four decimals.');
            }
            $line->count(StockLedger::format($q), $by);
        }
        $this->em->flush();
    }

    /**
     * Books every counted line's difference; uncounted lines count as zero
     * when asked, else they stay as they are.
     *
     * @return int movements booked
     *
     * @throws DocumentRuleException
     */
    public function post(Stocktake $stocktake, \DateTimeImmutable $countedOn, bool $uncountedAsZero, ?User $by): int
    {
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            // Two people posting at once: the second waits, then finds it posted.
            $conn->fetchOne('SELECT id FROM stocktakes WHERE id = ? FOR UPDATE', [$stocktake->getId()->toBinary()]);
            $this->em->refresh($stocktake);
            self::assertDraft($stocktake);

            $warehouse = $stocktake->getWarehouse();
            $bookings = [];
            $considered = [];
            foreach ($this->lines($stocktake) as $line) {
                $counted = $line->getCounted() ?? ($uncountedAsZero ? '0' : null);
                if ($counted === null) {
                    continue;
                }
                $difference = BigDecimal::of($counted)->minus($this->level($line->getProduct(), $warehouse));
                $considered[] = [$line, $difference];
                if (!$difference->isZero()) {
                    $bookings[] = new StockBooking($line->getProduct(), $warehouse, $difference, StockMovementReason::Stocktake, $countedOn, null, 'Inventur', null, $stocktake);
                }
            }
            if ($considered === []) {
                throw new DocumentRuleException('Count at least one article before posting.');
            }
            $this->ledger->book($bookings, $by);
            foreach ($considered as [$line, $difference]) {
                $line->markBooked(StockLedger::format($difference));
            }
            $stocktake->markPosted($countedOn, $by);
            $this->em->persist(new DomainEventLog('stocktake.posted', 'Stocktake', $stocktake->getId(), $warehouse->getWorkspace(), $by, ['lines' => \count($considered), 'movements' => \count($bookings)]));
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        return \count($bookings);
    }

    /** @throws DocumentRuleException */
    public function discard(Stocktake $stocktake): void
    {
        self::assertDraft($stocktake);
        $this->em->remove($stocktake);
        $this->em->flush();
    }

    /** @return list<StocktakeLine> */
    public function lines(Stocktake $stocktake): array
    {
        return $this->em->getRepository(StocktakeLine::class)->findBy(['stocktake' => $stocktake]);
    }

    private function addMissingLines(Stocktake $stocktake): int
    {
        $warehouse = $stocktake->getWarehouse();
        $present = [];
        if ($this->em->contains($stocktake) && !$this->em->getUnitOfWork()->isScheduledForInsert($stocktake)) {
            foreach ($this->lines($stocktake) as $line) {
                $present[$line->getProduct()->getId()->toRfc4122()] = true;
            }
        }
        /** @var list<Product> $products */
        $products = $this->em->createQuery(
            'SELECT p FROM '.Product::class.' p WHERE p.workspace = :ws AND p.stockTracked = true AND p.deletedAt IS NULL ORDER BY p.name ASC',
        )->setParameter('ws', $warehouse->getWorkspace())->getResult();
        $added = 0;
        foreach ($products as $product) {
            if (isset($present[$product->getId()->toRfc4122()])) {
                continue;
            }
            $this->em->persist(new StocktakeLine($stocktake, $product, StockLedger::format($this->level($product, $warehouse))));
            ++$added;
        }

        return $added;
    }

    private function level(Product $product, Warehouse $warehouse): BigDecimal
    {
        $q = $this->em->getConnection()->fetchOne(
            'SELECT quantity FROM stock_levels WHERE product_id = ? AND warehouse_id = ?',
            [$product->getId()->toBinary(), $warehouse->getId()->toBinary()],
        );

        return BigDecimal::of($q === false ? '0' : (string) $q);
    }

    /** @throws DocumentRuleException */
    private static function assertDraft(Stocktake $stocktake): void
    {
        if (!$stocktake->isDraft()) {
            throw new DocumentRuleException('The stocktake is already posted.', conflict: true);
        }
    }
}
