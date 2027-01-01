<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * SHA-256 over everything a posted document says: number, dates, parties,
 * address, currency, lines with their tax, totals. Stored when posting; a
 * later mismatch proves the row was altered outside the application
 * (GoBD "Unveränderbarkeit"). Canonical JSON: keys sorted at every level,
 * decimals at column scale, no spaces.
 */
final class BusinessDocumentHasher
{
    public function hash(BusinessDocument $document): string
    {
        $lines = [];
        foreach ($document->getLines() as $line) {
            \assert($line instanceof BusinessDocumentLine);
            $lines[] = [
                $line->getPosition(),
                $line->getLineType()->value,
                $line->getSku(),
                $line->getName(),
                $line->getDescription(),
                self::scaled($line->getQuantity(), 4),
                $line->getUnit(),
                self::scaled($line->getUnitPriceNet(), 4),
                self::scaled($line->getDiscountPercent(), 2),
                $line->getTaxCategory()?->value,
                self::scaled($line->getTaxRatePercent(), 2),
                $line->getNetMinor(),
            ];
        }
        usort($lines, static fn (array $a, array $b) => $a[0] <=> $b[0]);

        $content = [
            'type' => $document->getType()->value,
            'number' => $document->getNumber(),
            'documentDate' => $document->getDocumentDate()->format('Y-m-d'),
            'serviceDate' => $document->getServiceDate()?->format('Y-m-d'),
            'dueDate' => $document->getDueDate()?->format('Y-m-d'),
            'currency' => $document->getCurrency(),
            'seller' => $document->getSellerSnapshot(),
            'customer' => $document->getCustomerSnapshot(),
            'billingAddress' => $document->getBillingAddress(),
            'shippingAddress' => $document->getShippingAddress(),
            'paymentTerm' => $document->getPaymentTermText(),
            'corrects' => $document->getCorrects()?->getNumber(),
            'lines' => $lines,
            'net' => $document->getNetMinor(),
            'tax' => $document->getTaxMinor(),
            'gross' => $document->getGrossMinor(),
            'breakdown' => $document->getTaxBreakdown(),
        ];
        // Only when set, so documents posted before these fields existed keep their hash.
        if ($document->getServicePeriodStart() !== null) {
            $content['servicePeriodStart'] = $document->getServicePeriodStart()->format('Y-m-d');
        }
        if ($document->getPrepaidAt() !== null) {
            $content['prepaid'] = ['at' => $document->getPrepaidAt()->format('Y-m-d'), 'via' => $document->getPrepaidVia()];
        }
        // Only dunning notices carry it; leaving the key out otherwise keeps the hashes of earlier documents valid.
        if ($document->getDunningSnapshot() !== null) {
            $content['dunning'] = $document->getDunningSnapshot();
        }

        return hash('sha256', json_encode(self::canonical($content), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
    }

    /**
     * Decimals at their column scale: in memory a quantity may be "1", read
     * back from the database it is "1.0000" — the hash must not depend on which.
     */
    private static function scaled(?string $value, int $scale): ?string
    {
        return $value === null ? null : (string) BigDecimal::of($value)->toScale($scale, RoundingMode::HalfUp);
    }

    /**
     * Sorted keys at every level: MySQL's JSON type reorders object keys on
     * storage, so a snapshot read back differs in order from the one written.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
