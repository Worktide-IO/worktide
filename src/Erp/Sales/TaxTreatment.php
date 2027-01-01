<?php

declare(strict_types=1);

namespace App\Erp\Sales;

/** How a sale is taxed, from seller and customer (erp-plan 2.4). */
enum TaxTreatment: string
{
    /** Same country: the seller's regular rates. */
    case Domestic = 'domestic';
    /** EU → other EU country, customer with VAT id: tax-free supply / reverse charge. */
    case EuBusiness = 'eu_business';
    /** EU → other EU country, consumer: seller's rates; above the OSS threshold the destination rate applies (not automated). */
    case EuConsumer = 'eu_consumer';
    /** Across the EU border (CH ↔ DE/AT, any third country): export, tax-free. */
    case Export = 'export';
    /** Seller is a small business (DE § 19, AT § 6 Abs. 1 Z 27): no VAT. */
    case SmallBusiness = 'small_business';
}
