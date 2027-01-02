<?php

declare(strict_types=1);

namespace App\Erp\Purchasing;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Product;
use App\Entity\SupplierProduct;
use App\Entity\Workspace;
use App\Erp\Inventory\DocumentStock;
use App\Erp\Inventory\StockLedger;
use App\Erp\Sales\DocumentRuleException;
use App\Erp\Sales\TaxDeterminer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bestellvorschlag (E6c): which tracked articles to reorder, how many, from
 * whom.
 *
 * An article with a reorder point is proposed when what it can still count
 * on — available (stock − reserved) plus on order — has fallen below that
 * point. Quantity: the usual order quantity, at least the gap to the reorder
 * point (without an order quantity: just the gap); then at least the
 * supplier's minimum, rounded up to whole packs. The supplier is the
 * preferred one of the article, else its only one.
 *
 * Creating orders turns the chosen lines into purchase order drafts, one per
 * supplier, priced from the supplier articles; nothing is ordered until
 * someone posts them.
 */
final class ReorderProposal
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentStock $stock,
        private readonly TaxDeterminer $taxes,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @return list<array{product: Product, total: BigDecimal, reserved: BigDecimal, available: BigDecimal, onOrder: BigDecimal, gap: BigDecimal, quantity: BigDecimal, supplierProduct: ?SupplierProduct}>
     */
    public function proposals(Workspace $ws): array
    {
        /** @var list<Product> $products */
        $products = $this->em->createQuery(
            'SELECT p FROM ' . Product::class . ' p
              WHERE p.workspace = :ws AND p.deletedAt IS NULL AND p.stockTracked = true AND p.reorderPoint IS NOT NULL
              ORDER BY p.name ASC, p.id ASC',
        )->setParameter('ws', $ws)->getResult();
        if ($products === []) {
            return [];
        }
        $ids = array_map(static fn (Product $p) => $p->getId()->toBinary(), $products);
        $reserved = $this->stock->reserved($ids);
        $onOrder = $this->stock->onOrder($ids);
        $suppliers = $this->supplierArticles($products);

        $out = [];
        foreach ($products as $p) {
            $key = $p->getId()->toBinary();
            $total = BigDecimal::of($p->getStockQty() ?? '0');
            $held = BigDecimal::of($reserved[$key] ?? '0');
            $coming = BigDecimal::of($onOrder[$key] ?? '0');
            $available = $total->minus($held);
            $point = BigDecimal::of((string) $p->getReorderPoint());
            $gap = $point->minus($available->plus($coming));
            if (!$gap->isPositive()) {
                continue;
            }
            $sp = $suppliers[$p->getId()->toRfc4122()] ?? null;
            $out[] = [
                'product' => $p,
                'total' => $total,
                'reserved' => $held,
                'available' => $available,
                'onOrder' => $coming,
                'gap' => $gap,
                'quantity' => self::quantity($gap, $p->getReorderQuantity(), $sp),
                'supplierProduct' => $sp,
            ];
        }

        return $out;
    }

    /** The proposed quantity: order quantity or gap, the supplier's minimum, whole packs. */
    public static function quantity(BigDecimal $gap, ?string $orderQuantity, ?SupplierProduct $sp): BigDecimal
    {
        $q = $orderQuantity !== null ? BigDecimal::max(BigDecimal::of($orderQuantity), $gap) : $gap;
        if ($sp?->getMinOrderQuantity() !== null) {
            $q = BigDecimal::max($q, BigDecimal::of($sp->getMinOrderQuantity()));
        }
        $pack = $sp?->getPackSize() !== null ? BigDecimal::of($sp->getPackSize()) : null;
        if ($pack !== null && $pack->isPositive()) {
            $q = $q->dividedBy($pack, 0, RoundingMode::Ceiling)->multipliedBy($pack);
        }

        return $q->toScale(4);
    }

    /**
     * Purchase order drafts for the chosen articles, one per supplier.
     *
     * @param list<array{product: Product, quantity: BigDecimal}> $lines
     *
     * @return list<BusinessDocument>
     *
     * @throws DocumentRuleException
     */
    public function createOrders(Workspace $ws, array $lines): array
    {
        $suppliers = $this->supplierArticles(array_map(static fn (array $l) => $l['product'], $lines));
        /** @var array<string, array{0: Customer, 1: list<array{0: Product, 1: BigDecimal, 2: SupplierProduct}>}> $bySupplier */
        $bySupplier = [];
        foreach ($lines as ['product' => $product, 'quantity' => $quantity]) {
            $sp = $suppliers[$product->getId()->toRfc4122()] ?? null;
            if ($sp === null) {
                throw new DocumentRuleException('"{article}" has no supplier: add one on the article.', ['{article}' => $product->getName()]);
            }
            $key = $sp->getSupplier()->getId()->toRfc4122();
            $bySupplier[$key] ??= [$sp->getSupplier(), []];
            $bySupplier[$key][1][] = [$product, $quantity, $sp];
        }
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $ws]);

        $orders = [];
        foreach ($bySupplier as [$supplier, $items]) {
            $order = (new BusinessDocument())->setType(BusinessDocumentType::PurchaseOrder)->setCustomer($supplier);
            $order->setWorkspace($ws);
            $this->em->persist($order);
            $fallbackTax = $seller !== null ? ($this->taxes->suggestions($seller, $order)[0] ?? null) : null;
            $position = 0;
            foreach ($items as [$product, $quantity, $sp]) {
                $line = (new BusinessDocumentLine())
                    ->setDocument($order)
                    ->setPosition($position++)
                    ->setProduct($product)
                    ->setSku($product->getSku())
                    ->setName($product->getName())
                    ->setDescription($sp->getSupplierSku() !== null ? $this->translator->trans('your_sku', ['%sku%' => $sp->getSupplierSku()], 'documents') : null)
                    ->setQuantity(StockLedger::format($quantity))
                    ->setUnit($product->getUnit())
                    ->setUnitPriceNet($sp->getPurchasePriceNet() ?? '0')
                    ->setTaxCode($product->getTaxCode() ?? $product->getVariantParent()?->getTaxCode() ?? $fallbackTax);
                $line->setWorkspace($ws);
                $order->getLines()->add($line);
                $this->em->persist($line);
            }
            $orders[] = $order;
        }
        $this->em->flush();

        return $orders;
    }

    /**
     * Preferred supplier article per product (rfc id), else the only one.
     *
     * @param list<Product> $products
     *
     * @return array<string, SupplierProduct>
     */
    private function supplierArticles(array $products): array
    {
        if ($products === []) {
            return [];
        }
        /** @var list<SupplierProduct> $rows */
        $rows = $this->em->createQuery(
            'SELECT sp, s FROM ' . SupplierProduct::class . ' sp JOIN sp.supplier s WHERE sp.product IN (:products)',
        )->setParameter('products', $products)->getResult();
        $all = [];
        foreach ($rows as $sp) {
            $all[$sp->getProduct()->getId()->toRfc4122()][] = $sp;
        }
        $out = [];
        foreach ($all as $key => $list) {
            $preferred = array_values(array_filter($list, static fn (SupplierProduct $sp) => $sp->isPreferred()));
            if ($preferred !== []) {
                $out[$key] = $preferred[0];
            } elseif (\count($list) === 1) {
                $out[$key] = $list[0];
            }
        }

        return $out;
    }
}
