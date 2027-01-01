<?php

declare(strict_types=1);

namespace App\Erp\Accounting\Datev;

/**
 * Standard accounts of the two DATEV charts (SKR 03, SKR 04) a German
 * workspace starts its export with. Revenue accounts are DATEV automatic
 * accounts (the tax follows from the account), so no BU key is needed.
 * Tax codes without a safe default — 0 % rate, dunning fees (not taxable)
 * — stay unmapped: the export asks for an account instead of guessing.
 */
final class DatevChart
{
    public const array CHARTS = ['skr03', 'skr04'];

    /** @return array{bank: string, cash: string, collectiveDebtor: string, revenue: array<string, string>} */
    public static function defaults(string $chart): array
    {
        return match ($chart) {
            'skr04' => [
                'bank' => '1800',
                'cash' => '1600',
                'collectiveDebtor' => '10000',
                'revenue' => ['DE-19' => '4400', 'DE-7' => '4300', 'DE-EXEMPT' => '4100', 'DE-RC' => '4337', 'DE-IGL' => '4125', 'DE-EXPORT' => '4120'],
            ],
            default => [
                'bank' => '1200',
                'cash' => '1000',
                'collectiveDebtor' => '10000',
                'revenue' => ['DE-19' => '8400', 'DE-7' => '8300', 'DE-EXEMPT' => '8100', 'DE-RC' => '8337', 'DE-IGL' => '8125', 'DE-EXPORT' => '8120'],
            ],
        };
    }
}
