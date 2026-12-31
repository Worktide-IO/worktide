<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * ERP modules a workspace can switch on (docs/erp-plan.md, section 2.1).
 *
 * An agency should not see stock or marketplaces, a merchant needs all of it:
 * everything ERP-shaped is opt-in per workspace. NEVER rename a case value —
 * workspace_modules rows and the SPA reference these strings.
 */
enum WorkspaceModuleCode: string
{
    case Sales = 'sales';
    case EInvoice = 'einvoice';
    case Payments = 'payments';
    case AccountingExport = 'accounting_export';
    case Inventory = 'inventory';
    case Purchasing = 'purchasing';
    case Commerce = 'commerce';
    case BillingServices = 'billing_services';

    /**
     * Modules that must be enabled before this one can be. Direct
     * dependencies only; {@see self::requiresTransitively()} walks the graph.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::Sales, self::Inventory => [],
            self::EInvoice, self::Payments, self::AccountingExport, self::BillingServices => [self::Sales],
            self::Purchasing => [self::Inventory],
            // Marketplace orders become sales orders and reserve stock.
            self::Commerce => [self::Sales, self::Inventory],
        };
    }

    /** @return list<self> */
    public function requiresTransitively(): array
    {
        $seen = [];
        $stack = $this->requires();
        while ($stack !== []) {
            $module = array_pop($stack);
            if (isset($seen[$module->value])) {
                continue;
            }
            $seen[$module->value] = $module;
            array_push($stack, ...$module->requires());
        }

        return array_values($seen);
    }

    /**
     * Modules that depend on this one directly — they block switching it off.
     *
     * @return list<self>
     */
    public function requiredBy(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $other) => \in_array($this, $other->requires(), true),
        ));
    }
}
