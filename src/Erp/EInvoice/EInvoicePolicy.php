<?php

declare(strict_types=1);

namespace App\Erp\EInvoice;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\TaxCategory;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Erp\Sales\BusinessDocumentSnapshots;
use App\Erp\Sales\DocumentRuleException;
use App\Repository\WorkspaceModuleRepository;

/**
 * Which documents become e-invoices, and what they need before posting.
 *
 * With the workspace module `einvoice`, every posted invoice, credit note and
 * cancellation gets an XRechnung, archived and embedded into its PDF
 * (ZUGFeRD). The German rules demand data the PDF alone does not — refusing
 * the posting with a clear reason beats archiving an invalid e-invoice that
 * can never be corrected.
 */
final class EInvoicePolicy
{
    private const array TYPES = [BusinessDocumentType::Invoice, BusinessDocumentType::CreditNote, BusinessDocumentType::Cancellation];

    public function __construct(private readonly WorkspaceModuleRepository $modules) {}

    public function applies(BusinessDocument $document): bool
    {
        return \in_array($document->getType(), self::TYPES, true)
            && \in_array(WorkspaceModuleCode::EInvoice, $this->modules->enabledCodes($document->getWorkspace()), true);
    }

    /** @throws DocumentRuleException */
    public function assertComplete(BusinessDocument $document, CompanyProfile $seller): void
    {
        if (!$this->applies($document)) {
            return;
        }
        if ($seller->getPhone() === null || $seller->getEmail() === null) {
            throw new DocumentRuleException('E-invoices need the phone number and e-mail address of your company profile.');
        }
        if ($seller->getVatId() === null && $seller->getTaxNumber() === null) {
            throw new DocumentRuleException('E-invoices need the VAT ID or tax number of your company profile.');
        }
        if ($document->getType() === BusinessDocumentType::Invoice && $seller->getIban() === null) {
            throw new DocumentRuleException('E-invoices need the IBAN of your company profile.');
        }
        $customer = BusinessDocumentSnapshots::customer($document);
        if (($customer['email'] ?? null) === null && ($customer['leitwegId'] ?? null) === null) {
            throw new DocumentRuleException('E-invoices need the e-mail address or Leitweg-ID of the customer.');
        }
        foreach ($document->getLines() as $line) {
            if ($line->isItem()
                && \in_array($line->getTaxCategory() ?? $line->getTaxCode()?->getCategory(), [TaxCategory::ReverseCharge, TaxCategory::IntraCommunity], true)
                && ($seller->getVatId() === null || ($customer['vatId'] ?? null) === null)) {
                throw new DocumentRuleException('Reverse charge and intra-community supplies need the VAT IDs of both you and the customer.');
            }
        }
    }
}
