<?php

declare(strict_types=1);

namespace App\Erp\EInvoice;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\TaxCategory;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;

/**
 * XRechnung 3.0 (UN/CEFACT CII) of a posted invoice, credit note or
 * cancellation — built only from what posting froze (seller/customer
 * snapshots, lines, totals, tax breakdown), so it states exactly what the PDF
 * prints. XRechnung is the strictest CIUS of EN 16931: the same XML also
 * serves as the ZUGFeRD payload embedded in the PDF.
 *
 * What the German rules (BR-DE) need beyond the PDF — seller phone and e-mail,
 * a buyer reference, electronic addresses — is enforced before posting by
 * {@see EInvoicePolicy::assertComplete()}.
 */
final class XRechnungWriter
{
    /** UNTDID 1001 document type codes. */
    private const array TYPE_CODES = [
        'invoice' => '380',
        'credit_note' => '381',
        // A cancellation repeats the invoice with negated quantities: a corrected invoice.
        'cancellation' => '384',
    ];

    public function xml(BusinessDocument $document): string
    {
        $type = $document->getType();
        if ($document->isDraft() || !isset(self::TYPE_CODES[$type->value])) {
            throw new \LogicException('Only posted invoices, credit notes and cancellations become e-invoices.');
        }
        $seller = $document->getSellerSnapshot() ?? [];
        $customer = $document->getCustomerSnapshot() ?? [];
        $address = $document->getBillingAddress() ?? [];
        $currency = (string) $document->getCurrency();

        $b = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $b->setDocumentInformation((string) $document->getNumber(), self::TYPE_CODES[$type->value], self::date($document->getDocumentDate()), $currency);
        // BR-DE-15: a buyer reference is mandatory; public authorities route by their Leitweg-ID.
        $b->setDocumentBuyerReference($customer['leitwegId'] ?? $document->getCustomerReference() ?? $customer['customerNumber'] ?? $document->getNumber());
        if ($document->getSubject() !== null) {
            $b->addDocumentNote($document->getSubject());
        }
        $legal = array_filter([$seller['registerEntry'] ?? null, isset($seller['managingDirectors']) ? 'Geschäftsführung: ' . $seller['managingDirectors'] : null]);
        if ($legal !== []) {
            $b->addDocumentNote(implode("\n", $legal), null, 'REG');
        }

        // Seller (BG-4) with contact (BR-DE-2) and electronic address (BT-34).
        // BR-CO-26: without a VAT ID the seller needs another identifier —
        // the commercial register entry, else the tax number.
        $noVatId = ($seller['vatId'] ?? null) === null;
        $b->setDocumentSeller((string) ($seller['legalName'] ?? ''), $noVatId && ($seller['registerEntry'] ?? null) === null ? ($seller['taxNumber'] ?? null) : null);
        if ($noVatId && ($seller['registerEntry'] ?? null) !== null) {
            $b->setDocumentSellerLegalOrganisation($seller['registerEntry'], null, $seller['legalName'] ?? null);
        }
        if (($seller['vatId'] ?? null) !== null) {
            $b->addDocumentSellerTaxRegistration('VA', $seller['vatId']);
        }
        if (($seller['taxNumber'] ?? null) !== null) {
            $b->addDocumentSellerTaxRegistration('FC', $seller['taxNumber']);
        }
        $b->setDocumentSellerAddress($seller['addressLine1'] ?? null, $seller['addressLine2'] ?? null, null, $seller['zip'] ?? null, $seller['city'] ?? null, $seller['country'] ?? null);
        $b->setDocumentSellerContact(
            $seller['contactName'] ?? $seller['legalName'] ?? null,
            null,
            $seller['phone'] ?? null,
            null,
            $seller['email'] ?? null,
        );
        $b->setDocumentSellerCommunication('EM', $seller['email'] ?? null);

        // Buyer (BG-7).
        $b->setDocumentBuyer((string) ($customer['name'] ?? $address['recipient'] ?? ''), $customer['customerNumber'] ?? null);
        if (($customer['vatId'] ?? null) !== null) {
            $b->addDocumentBuyerTaxRegistration('VA', $customer['vatId']);
        }
        $b->setDocumentBuyerAddress($address['addressLine1'] ?? null, $address['addressLine2'] ?? null, null, $address['zip'] ?? null, $address['city'] ?? null, $address['country'] ?? null);
        if (($customer['leitwegId'] ?? null) !== null) {
            $b->setDocumentBuyerCommunication('0204', $customer['leitwegId']);
        } else {
            $b->setDocumentBuyerCommunication('EM', $customer['email'] ?? null);
        }

        // Deliver-to (BG-13): the shipping address; an intra-community supply
        // needs the destination country (BR-IC-12) even without one.
        $shipTo = $document->getShippingAddress();
        if ($shipTo === null && \in_array(TaxCategory::IntraCommunity->value, array_column($document->getTaxBreakdown(), 'category'), true)) {
            $shipTo = $address;
        }
        if ($shipTo !== null) {
            $b->setDocumentShipTo((string) ($shipTo['recipient'] ?? $customer['name'] ?? ''));
            $b->setDocumentShipToAddress($shipTo['addressLine1'] ?? null, $shipTo['addressLine2'] ?? null, null, $shipTo['zip'] ?? null, $shipTo['city'] ?? null, $shipTo['country'] ?? null);
        }

        // Delivery / service date (BT-72), as the PDF states it.
        $b->setDocumentSupplyChainEvent(self::date($document->getServiceDate() ?? $document->getDocumentDate()));
        // Invoicing period (BG-14) when the document states a Leistungszeitraum.
        if ($document->getServicePeriodStart() !== null && $document->getServiceDate() !== null) {
            $b->setDocumentBillingPeriod(self::date($document->getServicePeriodStart()), self::date($document->getServiceDate()), null);
        }
        if ($document->getCorrects() !== null) {
            $b->addDocumentInvoiceReferencedDocument((string) $document->getCorrects()->getNumber(), null, self::date($document->getCorrects()->getDocumentDate()));
        }

        // Payment (BG-16, BR-DE-1).
        $gross = self::money($document->getGrossMinor());
        $prepaid = $document->getPrepaidAt() !== null;
        if (($seller['iban'] ?? null) !== null) {
            $b->addDocumentPaymentMeanToCreditTransfer($seller['iban'], $seller['legalName'] ?? null, null, $seller['bic'] ?? null, $type === BusinessDocumentType::Invoice && !$prepaid ? $document->getNumber() : null);
        } else {
            $b->addDocumentPaymentMean('1');
        }
        if ($prepaid) {
            $b->addDocumentPaymentTerm(sprintf('Bereits bezahlt am %s%s.', $document->getPrepaidAt()->format('d.m.Y'), $document->getPrepaidVia() !== null ? ' per ' . $document->getPrepaidVia() : ''));
        } elseif ($type === BusinessDocumentType::Invoice) {
            $b->addDocumentPaymentTerm($document->getPaymentTermText(), $document->getDueDate() !== null ? self::date($document->getDueDate()) : null);
        } elseif ($gross > 0) {
            // BR-CO-25: a positive amount due needs terms or a due date.
            $b->addDocumentPaymentTerm('Der Betrag wird Ihnen erstattet.');
        }

        // Lines (BG-25); text lines carry no amounts and stay on the PDF only.
        $pos = 0;
        foreach ($document->getLines() as $line) {
            if (!$line->isItem()) {
                continue;
            }
            $this->addLine($b, $line, (string) ++$pos);
        }

        // VAT breakdown (BG-23), exactly as posted.
        foreach ($document->getTaxBreakdown() as $group) {
            $category = TaxCategory::from($group['category']);
            [$reason, $reasonCode] = self::exemption($category, (bool) ($seller['isSmallBusiness'] ?? false));
            $b->addDocumentTax(
                $category->untdidCode(),
                'VAT',
                self::money($group['netMinor']),
                self::money($group['taxMinor']),
                (float) $group['ratePercent'],
                $reason,
                $reasonCode,
            );
        }

        $net = self::money($document->getNetMinor());
        $b->setDocumentSummation(
            $gross,
            $prepaid ? 0.0 : $gross,
            $net,
            0.0,
            0.0,
            $net,
            self::money($document->getTaxMinor()),
            null,
            $prepaid ? $gross : 0.0,
        );

        return $b->getContent();
    }

    private function addLine(ZugferdDocumentBuilder $b, BusinessDocumentLine $line, string $id): void
    {
        $b->addNewPosition($id);
        $b->setDocumentPositionProductDetails($line->getName(), $line->getDescription(), $line->getSku());
        $price = BigDecimal::of($line->getUnitPriceNet());
        $discount = $line->getDiscountPercent();
        if ($discount !== null && BigDecimal::of($discount)->isPositive()) {
            $net = $price->multipliedBy(BigDecimal::of(100)->minus($discount))->dividedBy(100, 4, RoundingMode::HalfUp);
            $b->setDocumentPositionGrossPrice($price->toFloat());
            $b->addDocumentPositionGrossPriceAllowanceCharge($price->minus($net)->toFloat(), false);
            $b->setDocumentPositionNetPrice($net->toFloat());
        } else {
            $b->setDocumentPositionNetPrice($price->toFloat());
        }
        $b->setDocumentPositionQuantity(BigDecimal::of($line->getQuantity())->toFloat(), $line->getUnit());
        $category = $line->getTaxCategory() ?? TaxCategory::Standard;
        $b->addDocumentPositionTax($category->untdidCode(), 'VAT', (float) ($line->getTaxRatePercent() ?? '0'));
        $b->setDocumentPositionLineSummation(self::money($line->getNetMinor()));
    }

    /**
     * Exemption reason text and VATEX code (BT-120/121), required for every
     * category without VAT except zero-rated.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function exemption(TaxCategory $category, bool $smallBusiness): array
    {
        return match ($category) {
            TaxCategory::Exempt => [$smallBusiness ? 'Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemäß § 19 UStG' : 'Steuerfreie Leistung', null],
            TaxCategory::ReverseCharge => ['Steuerschuldnerschaft des Leistungsempfängers', 'VATEX-EU-AE'],
            TaxCategory::IntraCommunity => ['Steuerfreie innergemeinschaftliche Lieferung', 'VATEX-EU-IC'],
            TaxCategory::Export => ['Steuerfreie Ausfuhrlieferung', 'VATEX-EU-G'],
            TaxCategory::OutOfScope => ['Nicht steuerbar', 'VATEX-EU-O'],
            default => [null, null],
        };
    }

    private static function money(int|string $minor): float
    {
        return BigDecimal::of($minor)->dividedBy(100, 2)->toFloat();
    }

    private static function date(\DateTimeImmutable $d): \DateTime
    {
        return \DateTime::createFromImmutable($d);
    }
}
