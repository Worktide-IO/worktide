<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Entity\Customer;
use App\Entity\PriceList;
use App\Entity\PriceListEntry;
use App\Entity\Product;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The net unit price a new document line takes (E5a), in this order:
 *
 *  1. the customer's price list, if it applies on the day and is in the
 *     document's currency: the entry with the highest minimum quantity not
 *     above the line quantity — for the article, else for its variant parent;
 *  2. the article's own price, else its variant parent's — only when its
 *     currency is the document's (no conversion).
 *
 * Nothing found means no price: the line starts at 0 and the user enters one.
 */
final class PriceResolver
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * @return array{priceMinor: ?int, source: 'price_list'|'product'|'parent'|null, priceList: ?PriceList, minQuantity: ?string}
     */
    public function resolve(Product $product, ?Customer $customer, string $quantity, string $currency, \DateTimeImmutable $day): array
    {
        $currency = strtoupper($currency);
        $list = $customer?->getPriceList();
        if ($list !== null && $list->getWorkspace() === $product->getWorkspace() && $list->getCurrency() === $currency && $list->appliesOn($day)) {
            foreach (array_filter([$product, $product->getVariantParent()]) as $candidate) {
                $entry = $this->entry($list, $candidate, $quantity);
                if ($entry !== null) {
                    return ['priceMinor' => $entry->getPriceMinor(), 'source' => 'price_list', 'priceList' => $list, 'minQuantity' => $entry->getMinQuantity()];
                }
            }
        }
        foreach (['product' => $product, 'parent' => $product->getVariantParent()] as $source => $candidate) {
            if ($candidate !== null && $candidate->getPriceCents() !== null && strtoupper((string) ($candidate->getCurrency() ?? $currency)) === $currency) {
                return ['priceMinor' => $candidate->getPriceCents(), 'source' => $source, 'priceList' => null, 'minQuantity' => null];
            }
        }

        return ['priceMinor' => null, 'source' => null, 'priceList' => null, 'minQuantity' => null];
    }

    private function entry(PriceList $list, Product $product, string $quantity): ?PriceListEntry
    {
        // Highest step first; the first one the quantity reaches is the price.
        /** @var list<PriceListEntry> $entries */
        $entries = $this->em->getRepository(PriceListEntry::class)->findBy(['priceList' => $list, 'product' => $product], ['minQuantity' => 'DESC']);
        $qty = BigDecimal::of($quantity);
        foreach ($entries as $e) {
            if (BigDecimal::of($e->getMinQuantity())->isLessThanOrEqualTo($qty)) {
                return $e;
            }
        }

        return null;
    }
}
