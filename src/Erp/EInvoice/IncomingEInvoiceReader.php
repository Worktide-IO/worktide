<?php

declare(strict_types=1);

namespace App\Erp\EInvoice;

use App\Erp\VatId;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use horstoeko\zugferd\ZugferdDocumentPdfReaderExt;
use horstoeko\zugferd\ZugferdDocumentReader;
use horstoeko\zugferdublbridge\XmlConverterUblToCii;

/**
 * Reads an incoming e-invoice — XRechnung or ZUGFeRD/Factur-X, CII or UBL,
 * bare XML or embedded in a PDF — into plain data. UBL is converted to CII
 * first, so one reader serves both syntaxes.
 *
 * Input comes from strangers' mail: size is capped, XML with a DOCTYPE or
 * entity declaration is refused outright (an e-invoice never needs one), and
 * anything that does not parse as an invoice is a {@see NotAnEInvoiceException}.
 */
final class IncomingEInvoiceReader
{
    public const int MAX_BYTES = 20 * 1024 * 1024;

    /** @return array<string, mixed> see {@see \App\Entity\IncomingInvoice::fromExtract()} */
    public function read(string $bytes): array
    {
        if ($bytes === '' || \strlen($bytes) > self::MAX_BYTES) {
            throw new NotAnEInvoiceException('The file is empty or larger than 20 MB.');
        }
        if (str_starts_with($bytes, '%PDF-')) {
            try {
                $xml = ZugferdDocumentPdfReaderExt::getInvoiceDocumentContentFromContent($bytes);
            } catch (\Throwable) {
                throw new NotAnEInvoiceException('The PDF contains no e-invoice.');
            }
        } else {
            $xml = $bytes;
        }

        $head = substr(ltrim($xml, "\xEF\xBB\xBF \t\r\n"), 0, 4096);
        if (!str_starts_with($head, '<')) {
            throw new NotAnEInvoiceException('The file is neither XML nor a PDF with an e-invoice.');
        }
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new NotAnEInvoiceException('XML with a DOCTYPE or entities is not accepted.');
        }

        $syntax = 'cii';
        $originalProfile = null;
        if (preg_match('/urn:oasis:names:specification:ubl:schema:xsd:(Invoice|CreditNote)-2/', $head) === 1) {
            try {
                $xml = self::withKnownProfile($xml, static fn (string $x): string => XmlConverterUblToCii::fromString($x)->convert()->saveXmlString(), $originalProfile);
            } catch (\Throwable) {
                throw new NotAnEInvoiceException('The UBL invoice could not be read.');
            }
            $syntax = 'ubl';
        } elseif (!str_contains($head, 'CrossIndustryInvoice')) {
            throw new NotAnEInvoiceException('The XML is no XRechnung or ZUGFeRD invoice.');
        }

        try {
            $r = self::withKnownProfile($xml, static fn (string $x): ZugferdDocumentReader => ZugferdDocumentReader::readAndGuessFromContent($x), $originalProfile);
            $data = $this->extract($r);
            // The profile the sender declared, even where a base profile had to read it.
            $data['profile'] = mb_substr($originalProfile ?? $data['profile'], 0, 200);

            return $data + ['syntax' => $syntax];
        } catch (NotAnEInvoiceException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new NotAnEInvoiceException('The e-invoice could not be read.');
        }
    }

    /** @return array<string, mixed> */
    private function extract(ZugferdDocumentReader $r): array
    {
        $r->getDocumentInformation($number, $typeCode, $issueDate, $currency, $taxCurrency, $name, $language, $period);
        if ($number === null || trim($number) === '' || !$issueDate instanceof \DateTimeInterface) {
            throw new NotAnEInvoiceException('The e-invoice has no number or date.');
        }
        $r->getDocumentSeller($sellerName, $sellerIds, $sellerDescription);
        $r->getDocumentSellerTaxRegistration($taxReg);
        $vatId = self::str($taxReg['VA'] ?? null);
        $taxNumber = self::str($taxReg['FC'] ?? null);
        $vatId = $vatId !== null ? VatId::normalize($vatId) : null;
        $sellerName = trim((string) $sellerName);

        $r->getDocumentBuyerReference($buyerReference);
        $r->getDocumentBuyer($buyerName, $buyerIds, $buyerDescription);
        $r->getDocumentBuyerTaxRegistration($buyerTaxReg);
        $r->getDocumentSummation($grand, $duePayable, $lineTotal, $charges, $allowances, $taxBasis, $taxTotal, $rounding, $prepaid);

        $dueDate = null;
        $terms = [];
        if ($r->firstDocumentPaymentTerms()) {
            do {
                $r->getDocumentPaymentTerm($termText, $termDue, $mandate);
                if (self::str($termText) !== null) {
                    $terms[] = trim((string) $termText);
                }
                $dueDate ??= $termDue instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($termDue)->setTime(0, 0) : null;
            } while ($r->nextDocumentPaymentTerms());
        }
        $iban = null;
        if ($r->firstGetDocumentPaymentMeans()) {
            do {
                $r->getDocumentPaymentMeans($meansCode, $info, $cardType, $cardId, $holder, $buyerIban, $payeeIban, $accountName, $propId, $bic);
                $iban ??= self::str($payeeIban) !== null ? strtoupper(str_replace(' ', '', (string) $payeeIban)) : null;
            } while ($r->nextGetDocumentPaymentMeans());
        }
        $r->getDocumentGeneralPaymentInformation($creditorRef, $paymentReference);

        $lines = [];
        $lineSum = BigDecimal::zero();
        if ($r->firstDocumentPosition()) {
            do {
                $r->getDocumentPositionProductDetails($lineName, $lineDescription, $sku, $buyerSku, $globalType, $globalId);
                $r->getDocumentPositionNetPrice($netPrice, $basisQty, $basisUnit);
                $r->getDocumentPositionQuantity($qty, $unit, $freeQty, $freeUnit, $packQty, $packUnit);
                $r->getDocumentPositionLineSummation($lineNet, $lineAllowances);
                $category = null;
                $rate = null;
                if ($r->firstDocumentPositionTax()) {
                    $r->getDocumentPositionTax($category, $taxType, $rate, $calculated, $reason, $reasonCode);
                }
                $lineSum = $lineSum->plus(self::dec($lineNet));
                $lines[] = [
                    'name' => mb_substr(trim((string) $lineName), 0, 500),
                    'description' => self::str($lineDescription) !== null ? mb_substr((string) $lineDescription, 0, 2000) : null,
                    'sku' => self::str($sku),
                    'quantity' => (float) $qty,
                    'unit' => self::str($unit),
                    'netPrice' => (float) $netPrice,
                    'lineNetMinor' => self::minor($lineNet),
                    'taxCategory' => self::str($category),
                    'taxRatePercent' => $rate === null ? null : (float) $rate,
                ];
            } while ($r->nextDocumentPosition());
        }

        $breakdown = [];
        if ($r->firstDocumentTax()) {
            do {
                $r->getDocumentTax($cat, $type, $basis, $amount, $rate, $reason, $reasonCode, $lineBasis, $acBasis, $taxPoint, $dueCode);
                $breakdown[] = ['category' => (string) $cat, 'ratePercent' => (float) $rate, 'basisMinor' => self::minor($basis), 'taxMinor' => self::minor($amount)];
            } while ($r->nextDocumentTax());
        }

        $warnings = [];
        $net = self::minor($taxBasis ?? $lineTotal);
        $tax = self::minor($taxTotal);
        $gross = self::minor($grand);
        if ($net + $tax !== $gross) {
            $warnings[] = 'totals_mismatch';
        }
        if ($lines !== [] && $lineTotal !== null && !$lineSum->isEqualTo(self::dec($lineTotal))) {
            $warnings[] = 'lines_mismatch';
        }


        return [
            'documentNumber' => mb_substr(trim($number), 0, 100),
            'typeCode' => mb_substr((string) ($typeCode ?? '380'), 0, 3),
            'issueDate' => \DateTimeImmutable::createFromInterface($issueDate)->setTime(0, 0),
            'dueDate' => $dueDate,
            'currency' => strtoupper(mb_substr((string) ($currency ?? 'EUR'), 0, 3)),
            'netMinor' => $net,
            'taxMinor' => $tax,
            'grossMinor' => $gross,
            'duePayableMinor' => $duePayable === null ? $gross : self::minor($duePayable),
            'sellerName' => mb_substr($sellerName, 0, 200),
            'sellerVatId' => $vatId !== null ? mb_substr($vatId, 0, 40) : null,
            'sellerTaxNumber' => $taxNumber !== null ? mb_substr($taxNumber, 0, 40) : null,
            'sellerKey' => mb_substr($vatId ?? $taxNumber ?? ('name:' . mb_strtolower(preg_replace('/\s+/', ' ', $sellerName) ?? $sellerName)), 0, 200),
            'payeeIban' => $iban !== null ? mb_substr($iban, 0, 34) : null,
            'paymentReference' => self::str($paymentReference) !== null ? mb_substr((string) $paymentReference, 0, 140) : null,
            'buyerReference' => self::str($buyerReference) !== null ? mb_substr((string) $buyerReference, 0, 200) : null,
            'paymentTerms' => $terms === [] ? null : mb_substr(implode("\n", $terms), 0, 500),
            'profile' => mb_substr((string) $r->getProfileDefinitionParameter('contextparameter'), 0, 200),
            'lines' => $lines,
            'taxBreakdown' => $breakdown,
            'warnings' => $warnings,
            'buyerName' => self::str($buyerName),
            'buyerVatId' => self::str($buyerTaxReg['VA'] ?? null) !== null ? VatId::normalize((string) $buyerTaxReg['VA']) : null,
        ];
    }

    /**
     * Official XRechnung variants (extension, CVD) carry specification IDs the
     * library does not know, although their core is EN 16931. On that failure,
     * read again with the XRechnung 3.0 base ID (or plain EN 16931).
     *
     * @template T
     * @param callable(string): T $read
     * @return T
     */
    private static function withKnownProfile(string $xml, callable $read, ?string &$originalProfile): mixed
    {
        try {
            return $read($xml);
        } catch (\Throwable $e) {
            $pattern = '#(<(?:ram:ID|cbc:CustomizationID)>)\s*(urn:cen\.eu:en16931:2017[^<]*)(</)#';
            if (preg_match($pattern, $xml, $m) !== 1) {
                throw $e;
            }
            $base = str_starts_with($m[2], 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0')
                ? 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0'
                : 'urn:cen.eu:en16931:2017';
            if ($base === trim($m[2])) {
                throw $e;
            }
            $originalProfile ??= trim($m[2]);

            return $read((string) preg_replace($pattern, '${1}' . $base . '${3}', $xml, 1));
        }
    }

    private static function minor(float|int|null $amount): int
    {
        return self::dec($amount)->multipliedBy(100)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    private static function dec(float|int|null $amount): BigDecimal
    {
        // Via string: the float carries the decimal the XML stated (e.g. 235.6), not its binary noise.
        return BigDecimal::of($amount === null ? '0' : (string) $amount);
    }

    private static function str(mixed $v): ?string
    {
        if (!\is_string($v)) {
            return null;
        }
        $v = trim($v);

        return $v === '' ? null : $v;
    }
}
