<?php

declare(strict_types=1);

namespace App\Erp;

use App\Entity\Enum\TaxCategory;

/**
 * Starting set of tax codes for DE, AT and CH (decision of 01.01.2027: all
 * three from the start). Rates as of 01.01.2027:
 *  - DE: 19 % / 7 %, 0 % (e.g. solar systems, § 12 Abs. 3 UStG)
 *  - AT: 20 % / 13 % / 10 %
 *  - CH: 8.1 % / 2.6 % / 3.8 % accommodation, valid since 01.01.2024
 * plus the zero-rated treatments each country needs for cross-border trade.
 * Accounting keys are left empty: they depend on the chart of accounts.
 */
final class TaxCodeTemplates
{
    /**
     * @return list<array{code: string, name: string, country: string, category: TaxCategory, rate: string, validFrom: ?string}>
     */
    public static function all(): array
    {
        return [
            ['code' => 'DE-19', 'name' => 'Umsatzsteuer 19 %', 'country' => 'DE', 'category' => TaxCategory::Standard, 'rate' => '19.00', 'validFrom' => null],
            ['code' => 'DE-7', 'name' => 'Umsatzsteuer 7 %', 'country' => 'DE', 'category' => TaxCategory::Reduced, 'rate' => '7.00', 'validFrom' => null],
            ['code' => 'DE-0', 'name' => 'Nullsatz (§ 12 Abs. 3 UStG)', 'country' => 'DE', 'category' => TaxCategory::Zero, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'DE-EXEMPT', 'name' => 'Steuerfrei (§ 4 UStG)', 'country' => 'DE', 'category' => TaxCategory::Exempt, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'DE-RC', 'name' => 'Steuerschuldnerschaft des Leistungsempfängers (§ 13b UStG)', 'country' => 'DE', 'category' => TaxCategory::ReverseCharge, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'DE-IGL', 'name' => 'Innergemeinschaftliche Lieferung (§ 4 Nr. 1b UStG)', 'country' => 'DE', 'category' => TaxCategory::IntraCommunity, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'DE-EXPORT', 'name' => 'Ausfuhrlieferung (§ 4 Nr. 1a UStG)', 'country' => 'DE', 'category' => TaxCategory::Export, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'DE-NS', 'name' => 'Nicht steuerbar (z. B. Mahngebühr)', 'country' => 'DE', 'category' => TaxCategory::OutOfScope, 'rate' => '0.00', 'validFrom' => null],

            ['code' => 'AT-20', 'name' => 'Umsatzsteuer 20 %', 'country' => 'AT', 'category' => TaxCategory::Standard, 'rate' => '20.00', 'validFrom' => null],
            ['code' => 'AT-13', 'name' => 'Umsatzsteuer 13 %', 'country' => 'AT', 'category' => TaxCategory::Reduced, 'rate' => '13.00', 'validFrom' => null],
            ['code' => 'AT-10', 'name' => 'Umsatzsteuer 10 %', 'country' => 'AT', 'category' => TaxCategory::Reduced, 'rate' => '10.00', 'validFrom' => null],
            ['code' => 'AT-EXEMPT', 'name' => 'Steuerfrei (§ 6 UStG)', 'country' => 'AT', 'category' => TaxCategory::Exempt, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'AT-RC', 'name' => 'Übergang der Steuerschuld (§ 19 UStG)', 'country' => 'AT', 'category' => TaxCategory::ReverseCharge, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'AT-IGL', 'name' => 'Innergemeinschaftliche Lieferung (Art. 7 UStG)', 'country' => 'AT', 'category' => TaxCategory::IntraCommunity, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'AT-EXPORT', 'name' => 'Ausfuhrlieferung (§ 7 UStG)', 'country' => 'AT', 'category' => TaxCategory::Export, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'AT-NS', 'name' => 'Nicht steuerbar (z. B. Mahngebühr)', 'country' => 'AT', 'category' => TaxCategory::OutOfScope, 'rate' => '0.00', 'validFrom' => null],

            ['code' => 'CH-8.1', 'name' => 'MWST Normalsatz 8,1 %', 'country' => 'CH', 'category' => TaxCategory::Standard, 'rate' => '8.10', 'validFrom' => '2024-01-01'],
            ['code' => 'CH-2.6', 'name' => 'MWST reduzierter Satz 2,6 %', 'country' => 'CH', 'category' => TaxCategory::Reduced, 'rate' => '2.60', 'validFrom' => '2024-01-01'],
            ['code' => 'CH-3.8', 'name' => 'MWST Sondersatz Beherbergung 3,8 %', 'country' => 'CH', 'category' => TaxCategory::Special, 'rate' => '3.80', 'validFrom' => '2024-01-01'],
            ['code' => 'CH-EXEMPT', 'name' => 'Von der Steuer ausgenommen (Art. 21 MWSTG)', 'country' => 'CH', 'category' => TaxCategory::Exempt, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'CH-EXPORT', 'name' => 'Ausfuhr, von der Steuer befreit (Art. 23 MWSTG)', 'country' => 'CH', 'category' => TaxCategory::Export, 'rate' => '0.00', 'validFrom' => null],
            ['code' => 'CH-NS', 'name' => 'Nicht steuerbar (z. B. Mahngebühr)', 'country' => 'CH', 'category' => TaxCategory::OutOfScope, 'rate' => '0.00', 'validFrom' => null],
        ];
    }
}
