<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\TaxCategory;
use App\Erp\EInvoice\EInvoicePolicy;
use App\Erp\EInvoice\XRechnungWriter;
use App\Erp\Pdf\EpcQrCode;
use App\Erp\Pdf\SwissQrBill;
use App\Erp\Pdf\PdfRenderer;
use App\Erp\Pdf\PdfUnavailableException;
use Doctrine\ORM\EntityManagerInterface;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * The PDF of a sales document. A posted document is rendered once from its
 * frozen snapshots and archived in the file storage with a checksum; every
 * later request serves those same bytes (GoBD), even after the company
 * profile, the customer or the template changed. A draft is rendered live
 * as a preview and never stored.
 */
final class BusinessDocumentPdf
{
    public const string DOCUMENT_LOCALE = 'de';

    public function __construct(
        private readonly Environment $twig,
        private readonly PdfRenderer $renderer,
        #[Autowire(service: 'file_storage.filesystem')]
        private readonly FilesystemOperator $storage,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly EInvoicePolicy $einvoice,
        private readonly XRechnungWriter $xrechnung,
    ) {}

    /**
     * @throws PdfUnavailableException       no renderer configured or it failed
     * @throws ArchivedPdfTamperedException  the stored bytes no longer match their checksum
     */
    public function pdf(BusinessDocument $document): string
    {
        $path = $document->getPdfPath();
        if (!$document->isDraft() && $path !== null) {
            $bytes = $this->storage->read($path);
            if (!hash_equals((string) $document->getPdfChecksum(), hash('sha256', $bytes))) {
                throw new ArchivedPdfTamperedException(sprintf('The archived PDF of %s does not match its checksum.', $document->getNumber()));
            }

            return $bytes;
        }

        // The e-invoice first: it is archived even while the PDF service is down.
        $xml = $this->einvoiceXml($document);
        [$html, $footer, $appendix] = $this->localeSwitcher->runWithLocale(self::DOCUMENT_LOCALE, fn (): array => $this->renderPages($document));
        $bytes = $this->renderer->render($html, $footer, $appendix);
        if (!$document->isDraft()) {
            if ($xml !== null) {
                // ZUGFeRD: the archived XRechnung, byte for byte, inside a PDF/A-3.
                $bytes = (new ZugferdDocumentPdfMerger($xml, $bytes))->generateDocument()->downloadString();
            }
            $path = $this->archivePath($document, 'pdf');
            $this->storage->write($path, $bytes);
            $document->archivePdf($path, hash('sha256', $bytes));
            $this->em->flush();
        }

        return $bytes;
    }

    /**
     * The archived e-invoice XML of a posted document, archiving it on first
     * request; null where the document is no e-invoice.
     *
     * @throws ArchivedPdfTamperedException the stored XML no longer matches its checksum
     */
    public function einvoiceXml(BusinessDocument $document): ?string
    {
        if ($document->isDraft()) {
            return null;
        }
        $path = $document->getEinvoicePath();
        if ($path !== null) {
            $xml = $this->storage->read($path);
            if (!hash_equals((string) $document->getEinvoiceChecksum(), hash('sha256', $xml))) {
                throw new ArchivedPdfTamperedException(sprintf('The archived e-invoice of %s does not match its checksum.', $document->getNumber()));
            }

            return $xml;
        }
        if (!$this->einvoice->applies($document)) {
            return null;
        }
        $xml = $this->xrechnung->xml($document);
        $path = $this->archivePath($document, 'xml');
        $this->storage->write($path, $xml);
        $document->archiveEinvoice($path, hash('sha256', $xml));
        $this->em->flush();

        return $xml;
    }

    private function archivePath(BusinessDocument $document, string $extension): string
    {
        return sprintf('%s/erp/documents/%s.%s', $document->getWorkspace()->getId()->toRfc4122(), $document->getId()->toRfc4122(), $extension);
    }

    /** After posting: archive right away, but a missing renderer must not undo the posting — the first download archives then. */
    public function archiveQuietly(BusinessDocument $document): void
    {
        try {
            $this->pdf($document);
        } catch (PdfUnavailableException $e) {
            $this->logger->warning('PDF of {number} not archived yet: {reason}', ['number' => $document->getNumber(), 'reason' => $e->getMessage()]);
        } catch (\Throwable $e) {
            // The posting is committed already; answering 500 would make it look failed.
            $this->logger->error('Archiving {number} failed: {reason}', ['number' => $document->getNumber(), 'reason' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * Printed in German for now — never in the language of whoever downloads
     * it first, because the first render of a posted document is archived.
     */
    public function html(BusinessDocument $document): string
    {
        return $this->localeSwitcher->runWithLocale(self::DOCUMENT_LOCALE, fn (): string => $this->renderPages($document)[0]);
    }

    /** @return array{0: string, 1: string, 2: string|null} the document, its footer page and the Swiss QR-bill page */
    private function renderPages(BusinessDocument $document): array
    {
        $draft = $document->isDraft();
        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $document->getWorkspace()]);
        $seller = $draft ? ($profile?->snapshot() ?? []) : ($document->getSellerSnapshot() ?? []);
        $customer = $draft ? BusinessDocumentSnapshots::customer($document) : ($document->getCustomerSnapshot() ?? []);
        $currency = $document->getCurrency();
        $money = new \NumberFormatter('de_DE', \NumberFormatter::CURRENCY);
        $number = new \NumberFormatter('de_DE', \NumberFormatter::DECIMAL);
        $number->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 4);
        $fmt = static fn (int $minor): string => (string) $money->formatCurrency($minor / 100, $currency);

        $lines = $document->getLines()->toArray();
        usort($lines, static fn (BusinessDocumentLine $a, BusinessDocumentLine $b) => $a->getPosition() <=> $b->getPosition());
        $pos = 0;
        $rows = array_map(static function (BusinessDocumentLine $l) use (&$pos, $fmt, $number): array {
            $item = $l->isItem();

            return [
                'item' => $item,
                'pos' => $item ? ++$pos : null,
                'name' => $l->getName(),
                'sku' => $l->getSku(),
                'description' => $l->getDescription(),
                'quantity' => $item ? $number->format((float) $l->getQuantity()) : null,
                'unit' => $l->getUnit(),
                'unitPrice' => $item ? self::price($l->getUnitPriceNet()) : null,
                'discount' => $item && $l->getDiscountPercent() !== null && (float) $l->getDiscountPercent() !== 0.0 ? $number->format((float) $l->getDiscountPercent()) : null,
                'rate' => $item && $l->getTaxRatePercent() !== null ? $number->format((float) $l->getTaxRatePercent()) : null,
                'net' => $item ? $fmt($l->getNetMinor()) : null,
            ];
        }, $lines);

        $categories = array_values(array_unique(array_filter(array_map(
            static fn (BusinessDocumentLine $l) => $l->isItem() ? ($l->getTaxCategory() ?? $l->getTaxCode()?->getCategory())?->value : null,
            $lines,
        ))));

        $context = [
            'doc' => $document,
            'type' => $document->getType()->value,
            'draft' => $draft,
            'showPrices' => !\in_array($document->getType(), [BusinessDocumentType::DeliveryNote, BusinessDocumentType::GoodsReceipt], true),
            'seller' => $seller,
            'customer' => $customer,
            'address' => array_values(array_filter([
                ($document->getBillingAddress()['recipient'] ?? null) ?? ($customer['name'] ?? null),
                $document->getBillingAddress()['attention'] ?? null,
                $document->getBillingAddress()['addressLine1'] ?? null,
                $document->getBillingAddress()['addressLine2'] ?? null,
                trim(($document->getBillingAddress()['zip'] ?? '') . ' ' . ($document->getBillingAddress()['city'] ?? '')),
                self::foreignCountry($document->getBillingAddress()['country'] ?? null, $seller['country'] ?? null),
            ])),
            'rows' => $rows,
            'net' => $fmt($document->getNetMinor()),
            'gross' => $fmt($document->getGrossMinor()),
            'breakdown' => array_map(static fn (array $b) => [
                'category' => $b['category'],
                'rate' => $number->format((float) $b['ratePercent']),
                'net' => $fmt((int) $b['netMinor']),
                'tax' => $fmt((int) $b['taxMinor']),
            ], $document->getTaxBreakdown()),
            'notes' => self::taxNotes($categories, (bool) ($seller['isSmallBusiness'] ?? false), $seller['country'] ?? null),
            // Paid in advance: "payable within 14 days" would contradict the note.
            'paymentTermText' => $document->getPrepaidAt() !== null ? null : ($draft ? BusinessDocumentSnapshots::paymentTermText($document) : $document->getPaymentTermText()),
            'payment' => self::payment($document, $seller, $customer),
            'corrects' => $document->getCorrects(),
            'dunning' => self::dunning($document, $fmt),
        ];

        return [
            $this->twig->render('erp/business_document.html.twig', $context),
            $this->twig->render('erp/business_document_footer.html.twig', $context),
            isset($context['payment']['swiss']) ? $this->twig->render('erp/qr_bill.html.twig', $context) : null,
        ];
    }

    /**
     * Invoices only: either the advance-payment note, the Swiss QR-bill (a
     * CH/LI account, CHF or EUR: Swiss banking apps expect it) printed as
     * its own last page, or an EPC/GiroCode (EUR) with the bank details
     * spelled out next to it.
     *
     * @param array<string, mixed> $seller
     * @param array<string, mixed> $customer
     * @return array<string, mixed>|null
     */
    private static function payment(BusinessDocument $document, array $seller, array $customer): ?array
    {
        $dunning = $document->getType() === BusinessDocumentType::DunningNotice ? $document->getDunningSnapshot() : null;
        if ($document->getType() !== BusinessDocumentType::Invoice && $dunning === null) {
            return null;
        }
        if ($document->getPrepaidAt() !== null) {
            return ['prepaidAt' => $document->getPrepaidAt()->format('d.m.Y'), 'prepaidVia' => $document->getPrepaidVia()];
        }
        $iban = (string) ($seller['iban'] ?? '');
        $name = (string) ($seller['legalName'] ?? '');
        // A dunning notice asks for everything still owed, under the invoice's number — that is what the bank match looks for.
        $amount = $dunning !== null ? (int) $dunning['totalMinor'] : $document->getGrossMinor();
        $reference = $dunning !== null ? (string) ($dunning['invoice']['number'] ?? '') : (string) ($document->getNumber() ?? '');
        if ($amount <= 0) {
            return null;
        }

        if (SwissQrBill::appliesTo($iban, $document->getCurrency())) {
            $billing = $document->getBillingAddress() ?? [];
            $bill = SwissQrBill::build(
                ['name' => $name, 'street' => $seller['addressLine1'] ?? null, 'postalCode' => $seller['zip'] ?? null, 'town' => $seller['city'] ?? null, 'country' => $seller['country'] ?? null],
                $iban,
                $amount,
                $document->getCurrency(),
                [
                    'name' => (string) (($billing['recipient'] ?? null) ?? ($customer['name'] ?? '')),
                    'street' => $billing['addressLine1'] ?? null,
                    'postalCode' => $billing['zip'] ?? null,
                    'town' => $billing['city'] ?? null,
                    'country' => $billing['country'] ?? null,
                ],
                // A draft has no number yet; its preview bill carries a placeholder reference.
                $reference !== '' ? $reference : '0',
            );
            if ($bill !== null) {
                return ['swiss' => $bill + ['qr' => SwissQrBill::svg($bill['payload'])]];
            }
            // No valid bill (e.g. incomplete address): fall through; a CH IBAN in EUR still gets the EPC code.
        }

        $payload = EpcQrCode::payload($name, $iban, $seller['bic'] ?? null, $amount, $document->getCurrency(), $reference);
        if ($payload === null) {
            return null;
        }

        return [
            'qr' => EpcQrCode::svg($payload),
            'name' => $name,
            'iban' => trim(chunk_split(strtoupper((string) preg_replace('/\s+/', '', $iban)), 4, ' ')),
            'bic' => $seller['bic'] ?? null,
            'reference' => $reference,
        ];
    }

    /**
     * The statement a dunning notice prints above its lines.
     *
     * @return array<string, mixed>|null
     */
    private static function dunning(BusinessDocument $document, \Closure $fmt): ?array
    {
        $s = $document->getType() === BusinessDocumentType::DunningNotice ? $document->getDunningSnapshot() : null;
        if ($s === null) {
            return null;
        }
        $date = static fn (?string $d): string => $d === null ? '' : (new \DateTimeImmutable($d))->format('d.m.Y');

        return [
            'levelName' => (string) $s['levelName'],
            'invoice' => (string) ($s['invoice']['number'] ?? ''),
            'invoiceDate' => $date($s['invoice']['documentDate'] ?? null),
            'dueDate' => $date($s['invoice']['dueDate'] ?? null),
            'gross' => $fmt((int) $s['invoice']['grossMinor']),
            'paid' => (int) $s['invoice']['paidMinor'] > 0 ? $fmt((int) $s['invoice']['paidMinor']) : null,
            'open' => $fmt((int) $s['invoice']['openMinor']),
            'earlierFees' => (int) $s['earlierFeesMinor'] > 0 ? $fmt((int) $s['earlierFeesMinor']) : null,
            'fee' => (int) $s['feeMinor'] > 0 ? $fmt((int) $s['feeMinor']) : null,
            'total' => $fmt((int) $s['totalMinor']),
            'deadline' => $date($s['deadline'] ?? null),
        ];
    }

    /** Up to 4 decimals, at least 2: 19.9 → "19,90", 0.1234 → "0,1234". */
    private static function price(string $value): string
    {
        $f = new \NumberFormatter('de_DE', \NumberFormatter::DECIMAL);
        $f->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 2);
        $f->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 4);

        return (string) $f->format((float) $value);
    }

    /** DIN 5008: the country line only for a foreign recipient, in capitals. */
    private static function foreignCountry(?string $country, ?string $sellerCountry): ?string
    {
        if ($country === null || $country === $sellerCountry) {
            return null;
        }

        return mb_strtoupper(\Locale::getDisplayRegion('-' . $country, 'de') ?: $country);
    }

    /**
     * Mandatory notes for zero-rated lines (Art. 226 VAT Directive) and for
     * small businesses. Translation keys of the "documents" domain.
     *
     * @param list<string> $categories
     * @return list<string>
     */
    private static function taxNotes(array $categories, bool $smallBusiness, ?string $sellerCountry): array
    {
        $notes = [];
        if ($smallBusiness) {
            $notes[] = match ($sellerCountry) {
                'DE' => 'note.small_business_de',
                'AT' => 'note.small_business_at',
                default => 'note.small_business',
            };
        }
        foreach ([TaxCategory::ReverseCharge, TaxCategory::IntraCommunity, TaxCategory::Export] as $c) {
            if (\in_array($c->value, $categories, true)) {
                $notes[] = 'note.' . $c->value;
            }
        }

        return $notes;
    }
}
