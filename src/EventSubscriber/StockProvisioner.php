<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Enum\StockMovementReason;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\StockLevel;
use App\Entity\StockMovement;
use App\Entity\Warehouse;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\Inventory\StockLedger;
use App\Module\ModuleRegistry;
use Brick\Math\BigDecimal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Where stock tracking begins (E5b), in the same flush as the change that
 * starts it:
 *
 *  - the inventory module goes on: a default warehouse "Hauptlager" if the
 *    workspace has none, and every article that already carries a stock
 *    quantity becomes tracked with that quantity as its opening balance —
 *    shops keep seeing the same number, now explained by the journal;
 *  - an article is switched to tracked while the module is on: its current
 *    quantity is its opening balance;
 *  - a warehouse becomes the default: the mark leaves the previous one
 *    (after the write, inside the flush's transaction).
 *
 * Opening balances are plain journal rows (reason "opening"); they do not
 * change the article's total, which is why they bypass StockLedger.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
final class StockProvisioner
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $handled = [];
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if ($entity instanceof WorkspaceModule && $entity->getCode() === WorkspaceModuleCode::Inventory && $entity->isEnabled()
                && ($uow->isScheduledForInsert($entity) || ($uow->getEntityChangeSet($entity)['enabled'][1] ?? null) === true)) {
                foreach ($this->moduleOn($em, $entity->getWorkspace()) as $id) {
                    $handled[$id] = true;
                }
            }
        }

        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates()] as $entity) {
            if ($entity instanceof Product && $entity->isStockTracked() && !isset($handled[spl_object_id($entity)])) {
                $turnedOn = $uow->isScheduledForInsert($entity) || ($uow->getEntityChangeSet($entity)['stockTracked'][1] ?? null) === true;
                if ($turnedOn && $this->modules->isEnabled($entity->getWorkspace(), WorkspaceModuleCode::Inventory)) {
                    $warehouse = $this->defaultWarehouse($em, $entity->getWorkspace());
                    if ($warehouse !== null) {
                        $this->opening($em, $entity, $warehouse);
                    }
                }
            }
        }
    }

    /** @return list<int> object ids of the articles it opened */
    private function moduleOn(EntityManagerInterface $em, Workspace $workspace): array
    {
        $warehouse = $this->defaultWarehouse($em, $workspace);
        if ($warehouse === null) {
            $warehouse = (new Warehouse())->setName('Hauptlager')->setCode('MAIN')->setIsDefault(true);
            $warehouse->setWorkspace($workspace);
            $this->schedule($em, $warehouse);
        }

        $products = $em->createQuery(
            'SELECT p FROM App\Entity\Product p
             WHERE p.workspace = :ws AND p.deletedAt IS NULL
               AND (p.stockTracked = true OR (p.stockQty IS NOT NULL AND p.stockQty <> 0))
               AND NOT EXISTS (SELECT l.id FROM App\Entity\StockLevel l WHERE l.product = p)'
        )->setParameter('ws', $workspace)->getResult();

        $ids = [];
        foreach ($products as $product) {
            /** @var Product $product */
            if (!$product->isStockTracked()) {
                $product->setStockTracked(true);
                $this->recompute($em, $product);
            }
            $this->opening($em, $product, $warehouse);
            $ids[] = spl_object_id($product);
        }

        return $ids;
    }

    private function opening(EntityManagerInterface $em, Product $product, Warehouse $warehouse): void
    {
        $qty = BigDecimal::of($product->getStockQty() ?? '0');
        if ($qty->isZero()) {
            return;
        }
        $formatted = StockLedger::format($qty);
        $level = new StockLevel($product, $warehouse);
        $level->setQuantity($formatted);
        $this->schedule($em, $level);
        $this->schedule($em, (new StockMovement($product, $warehouse, $formatted, $formatted, StockMovementReason::Opening, new \DateTimeImmutable('today'), null))
            ->setNote('Bestand bei Beginn der Lagerführung'));
    }

    private function defaultWarehouse(EntityManagerInterface $em, Workspace $workspace): ?Warehouse
    {
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $pending) {
            if ($pending instanceof Warehouse && $pending->getWorkspace() === $workspace && $pending->isDefault()) {
                return $pending;
            }
        }

        return $em->getRepository(Warehouse::class)->findOneBy(['workspace' => $workspace, 'isDefault' => true]);
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->moveDefaultMark($args->getObjectManager(), $args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->moveDefaultMark($args->getObjectManager(), $args->getObject());
    }

    /**
     * Inside the flush's transaction (post-write events), so the mark is never
     * lost when the flush fails. Idempotent: clearing the others twice is harmless.
     */
    private function moveDefaultMark(EntityManagerInterface $em, object $warehouse): void
    {
        if (!$warehouse instanceof Warehouse || !$warehouse->isDefault()) {
            return;
        }
        $em->getConnection()->executeStatement(
            'UPDATE warehouses SET is_default = 0 WHERE workspace_id = ? AND id <> ?',
            [$warehouse->getWorkspace()->getId()->toBinary(), $warehouse->getId()->toBinary()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        foreach ($em->getUnitOfWork()->getIdentityMap()[Warehouse::class] ?? [] as $other) {
            if ($other !== $warehouse && $other->getWorkspace() === $warehouse->getWorkspace() && $other->isDefault()) {
                // Keep loaded copies in step without scheduling an update the guard would refuse.
                $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($other), 'isDefault', false);
                $ref = new \ReflectionProperty(Warehouse::class, 'isDefault');
                $ref->setValue($other, false);
            }
        }
    }

    private function schedule(EntityManagerInterface $em, object $entity): void
    {
        $em->persist($entity);
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata($entity::class), $entity);
    }

    private function recompute(EntityManagerInterface $em, object $entity): void
    {
        $uow = $em->getUnitOfWork();
        $meta = $em->getClassMetadata($entity::class);
        if ($uow->isScheduledForUpdate($entity) || $uow->isScheduledForInsert($entity)) {
            $uow->recomputeSingleEntityChangeSet($meta, $entity);
        } else {
            $uow->computeChangeSet($meta, $entity);
        }
    }
}
