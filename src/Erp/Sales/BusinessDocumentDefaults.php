<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\PartnerAddressType;
use App\Entity\PartnerAddress;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * Fills a new document from its customer where the request left fields
 * empty: billing and shipping address (preferred partner address, else the
 * customer's own address), payment term, currency (customer's, else the
 * company's base currency). Converted and cancellation documents arrive
 * filled and are left alone.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final class BusinessDocumentDefaults
{
    public function prePersist(PrePersistEventArgs $args): void
    {
        $document = $args->getObject();
        if (!$document instanceof BusinessDocument || !$document->isDraft() || $document->getCustomer() === null) {
            return;
        }
        $em = $args->getObjectManager();
        $customer = $document->getCustomer();

        if (!$document->hasCurrency()) {
            $company = $em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $document->getWorkspace()]);
            $document->setCurrency($customer->getDefaultCurrency() ?? $company?->getBaseCurrency() ?? 'EUR');
        }
        if ($document->getPaymentTerm() === null && $document->getSource() === null) {
            // A supplier grants us its own terms.
            $document->setPaymentTerm($document->getType()->isPurchase() ? $customer->getSupplierPaymentTerm() : $customer->getPaymentTerm());
        }

        $addresses = $em->getRepository(PartnerAddress::class)->findBy(['customer' => $customer], ['preferred' => 'DESC']);
        $pick = static function (PartnerAddressType $type) use ($addresses): ?PartnerAddress {
            foreach ($addresses as $a) {
                if ($a->getType() === $type) {
                    return $a;
                }
            }

            return null;
        };
        $name = $customer->getLegalName() ?? $customer->getName();

        if ($document->getBillingAddress() === null) {
            $billing = $pick(PartnerAddressType::Billing);
            $document->setBillingAddress($billing !== null ? self::fromPartnerAddress($billing, $name) : [
                'recipient' => $name,
                'attention' => null,
                'addressLine1' => $customer->getAddressLine1(),
                'addressLine2' => $customer->getAddressLine2(),
                'zip' => $customer->getZip(),
                'city' => $customer->getCity(),
                'country' => $customer->getCountry(),
            ]);
        }
        // Purchases are delivered to us, not to the supplier's shipping address.
        if ($document->getShippingAddress() === null && !$document->getType()->isPurchase() && ($shipping = $pick(PartnerAddressType::Shipping)) !== null) {
            $document->setShippingAddress(self::fromPartnerAddress($shipping, $name));
        }
    }

    /** @return array<string, string|null> */
    private static function fromPartnerAddress(PartnerAddress $a, string $name): array
    {
        return [
            'recipient' => $a->getRecipient() ?? $name,
            'attention' => $a->getAttention(),
            'addressLine1' => $a->getAddressLine1(),
            'addressLine2' => $a->getAddressLine2(),
            'zip' => $a->getZip(),
            'city' => $a->getCity(),
            'country' => $a->getCountry(),
        ];
    }
}
