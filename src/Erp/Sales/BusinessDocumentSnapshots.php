<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\Enum\BusinessDocumentType;

/**
 * What a document prints about its customer and its payment term. Posting
 * freezes exactly this; the draft preview shows the same, live.
 */
final class BusinessDocumentSnapshots
{
    /** @return array<string, mixed> */
    public static function customer(BusinessDocument $document): array
    {
        $customer = $document->getCustomer();

        return [
            'name' => $customer->getLegalName() ?? $customer->getName(),
            // Our customer number means nothing to a supplier.
            'customerNumber' => $document->getType()->isPurchase() ? null : $customer->getCustomerNumber(),
            'vatId' => $customer->getVatId(),
            'taxNumber' => $customer->getTaxNumber(),
            'isCompany' => $customer->isCompany(),
            'email' => $customer->getInvoiceEmail() ?? $customer->getEmail(),
            'leitwegId' => $customer->getLeitwegId(),
        ];
    }

    public static function paymentTermText(BusinessDocument $document): ?string
    {
        $term = $document->getPaymentTerm();
        if ($term === null || !\in_array($document->getType(), [BusinessDocumentType::Invoice, BusinessDocumentType::Order, BusinessDocumentType::Quote, BusinessDocumentType::PurchaseOrder], true)) {
            return null;
        }

        return $term->getPrintText() ?? $term->getName();
    }
}
