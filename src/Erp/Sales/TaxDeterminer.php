<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\TaxCategory;
use App\Entity\TaxCode;
use App\Erp\VatId;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suggests the tax treatment and the fitting tax codes for a document, from
 * the seller's country and the customer's country, company status and VAT
 * id (erp-plan 2.4). A suggestion only: the person drafting picks the code
 * per line; posting checks that every code belongs to the seller's country.
 *
 * Not automated: OSS (destination rates for EU consumers above the
 * threshold) and the goods-vs-services split of cross-border B2B sales —
 * both codes are offered, the line decides.
 */
final class TaxDeterminer
{
    /** ISO 3166-1 codes of the EU member states (GR, not the VAT prefix EL). */
    private const array EU = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE',
        'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    public function __construct(private readonly EntityManagerInterface $em) {}

    public static function isEu(string $country): bool
    {
        return \in_array(strtoupper($country), self::EU, true);
    }

    public function treatment(CompanyProfile $seller, BusinessDocument $document): TaxTreatment
    {
        if ($seller->isSmallBusiness()) {
            return TaxTreatment::SmallBusiness;
        }
        $customer = $document->getCustomer();
        $country = strtoupper((string) ($document->getBillingAddress()['country'] ?? $customer?->getCountry() ?? ''));
        $own = $seller->getCountry();
        if ($country === '' || $country === $own) {
            return TaxTreatment::Domestic;
        }
        if (self::isEu($own) && self::isEu($country)) {
            $vatId = $customer?->getVatId();
            $business = $customer !== null && $customer->isCompany() && $vatId !== null && VatId::isValid(VatId::normalize($vatId));

            return $business ? TaxTreatment::EuBusiness : TaxTreatment::EuConsumer;
        }

        return TaxTreatment::Export;
    }

    /**
     * Codes of the seller's country that fit the treatment, most likely first.
     *
     * @return list<TaxCode>
     */
    public function suggestions(CompanyProfile $seller, BusinessDocument $document): array
    {
        $categories = match ($this->treatment($seller, $document)) {
            TaxTreatment::Domestic, TaxTreatment::EuConsumer => [TaxCategory::Standard, TaxCategory::Reduced, TaxCategory::Special, TaxCategory::Zero, TaxCategory::Exempt, TaxCategory::ReverseCharge],
            TaxTreatment::EuBusiness => [TaxCategory::IntraCommunity, TaxCategory::ReverseCharge],
            TaxTreatment::Export => [TaxCategory::Export],
            TaxTreatment::SmallBusiness => [TaxCategory::Exempt],
        };
        $date = $document->getServiceDate() ?? $document->getDocumentDate();
        $codes = array_filter(
            $this->em->getRepository(TaxCode::class)->findBy(['workspace' => $document->getWorkspace(), 'country' => $seller->getCountry(), 'active' => true], ['position' => 'ASC']),
            static fn (TaxCode $c) => \in_array($c->getCategory(), $categories, true)
                && ($c->getValidFrom() === null || $c->getValidFrom() <= $date)
                && ($c->getValidTo() === null || $c->getValidTo() >= $date),
        );
        usort($codes, static fn (TaxCode $a, TaxCode $b) => array_search($a->getCategory(), $categories, true) <=> array_search($b->getCategory(), $categories, true) ?: $a->getPosition() <=> $b->getPosition());

        return array_values($codes);
    }
}
