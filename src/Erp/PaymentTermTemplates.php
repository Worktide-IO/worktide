<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Payment terms a workspace starts with when sales or purchasing is switched
 * on. Common German B2B terms; the workspace adapts or switches them off.
 */
final class PaymentTermTemplates
{
    /** @return list<array{code: string, name: string, netDays: int, discountPercent: ?string, discountDays: ?int}> */
    public static function all(): array
    {
        return [
            ['code' => 'SOFORT', 'name' => 'Sofort ohne Abzug', 'netDays' => 0, 'discountPercent' => null, 'discountDays' => null],
            ['code' => 'NETTO-14', 'name' => '14 Tage netto', 'netDays' => 14, 'discountPercent' => null, 'discountDays' => null],
            ['code' => 'NETTO-30', 'name' => '30 Tage netto', 'netDays' => 30, 'discountPercent' => null, 'discountDays' => null],
            ['code' => 'SKONTO-2-14-30', 'name' => '14 Tage 2 % Skonto, 30 Tage netto', 'netDays' => 30, 'discountPercent' => '2.00', 'discountDays' => 14],
        ];
    }
}
