<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentType;
use App\Erp\Money\TaxLine;
use App\Erp\Money\TotalsCalculator;

/**
 * Computes a draft document from its lines: each item line takes category
 * and rate from its tax code and gets its net amount; the document gets
 * net, tax, gross and the tax breakdown (TotalsCalculator, EN 16931
 * rounding). Works in memory; the caller persists.
 */
final class BusinessDocumentCalculator
{
    public function __construct(private readonly TotalsCalculator $calculator) {}

    /**
     * @param iterable<BusinessDocumentLine> $lines the document's current lines
     * @return list<BusinessDocumentLine> lines whose stored figures changed
     */
    public function recalculate(BusinessDocument $document, iterable $lines): array
    {
        $all = [];
        foreach ($lines as $line) {
            $all[] = $line;
        }
        usort($all, static fn (BusinessDocumentLine $a, BusinessDocumentLine $b) => $a->getPosition() <=> $b->getPosition());
        $items = array_values(array_filter($all, static fn (BusinessDocumentLine $l) => $l->isItem() && $l->getTaxCode() !== null));

        // A cancellation mirrors its invoice exactly: its lines keep the
        // category and rate copied from there, even if the tax code's rate has
        // changed since (CH raised its rates on 1.1.2024). Everything else
        // takes them from the tax code.
        $frozen = $document->getType() === BusinessDocumentType::Cancellation;
        $taxOf = static fn (BusinessDocumentLine $l): array => $frozen && $l->getTaxCategory() !== null && $l->getTaxRatePercent() !== null
            ? [$l->getTaxCategory(), $l->getTaxRatePercent()]
            : [$l->getTaxCode()->getCategory(), $l->getTaxCode()->getRatePercent()];

        $totals = $this->calculator->calculate($document->getCurrency(), array_map(
            static fn (BusinessDocumentLine $l) => new TaxLine($l->getQuantity(), $l->effectiveUnitPrice(), $taxOf($l)[1], $taxOf($l)[0]),
            $items,
        ));

        $changed = [];
        foreach ($items as $i => $line) {
            [$category, $rate] = $taxOf($line);
            if ($line->getTaxCategory() !== $category || $line->getTaxRatePercent() !== $rate || $line->getNetMinor() !== $totals->lineNetMinor[$i]) {
                $line->applyTax($category, $rate, $totals->lineNetMinor[$i]);
                $changed[] = $line;
            }
        }
        foreach ($all as $line) {
            if ((!$line->isItem() || $line->getTaxCode() === null) && ($line->getNetMinor() !== 0 || $line->getTaxCategory() !== null)) {
                $line->applyTax(null, null, 0);
                $changed[] = $line;
            }
        }

        $document->applyTotals(
            $totals->netMinor,
            $totals->taxMinor,
            $totals->grossMinor,
            array_map(static fn (array $g) => [
                'category' => $g['category']->value,
                'ratePercent' => $g['ratePercent'],
                'netMinor' => $g['netMinor'],
                'taxMinor' => $g['taxMinor'],
            ], $totals->taxBreakdown),
        );

        return $changed;
    }
}
