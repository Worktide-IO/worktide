<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Kinds of business documents (docs/erp-plan.md, section 2.3). Each has its
 * own number range per workspace. NEVER rename a case value.
 */
enum BusinessDocumentType: string
{
    case Quote = 'quote';
    case Order = 'order';
    case DeliveryNote = 'delivery_note';
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';
    case Cancellation = 'cancellation';
    case DunningNotice = 'dunning_notice';
    case PurchaseOrder = 'purchase_order';
    case GoodsReceipt = 'goods_receipt';

    /** The module whose activation provisions this type's number range. */
    public function module(): WorkspaceModuleCode
    {
        return match ($this) {
            self::PurchaseOrder, self::GoodsReceipt => WorkspaceModuleCode::Purchasing,
            default => WorkspaceModuleCode::Sales,
        };
    }

    /**
     * Default pattern for a new range. Invoices, credit notes and
     * cancellations restart yearly (common practice, and the year in the
     * number keeps them unique); the rest counts on.
     */
    public function defaultPattern(): string
    {
        return match ($this) {
            self::Quote => 'AN-{YYYY}-{#####}',
            self::Order => 'AB-{YYYY}-{#####}',
            self::DeliveryNote => 'LS-{YYYY}-{#####}',
            self::Invoice => 'RE-{YYYY}-{#####}',
            self::CreditNote => 'GS-{YYYY}-{#####}',
            self::Cancellation => 'ST-{YYYY}-{#####}',
            self::DunningNotice => 'MA-{YYYY}-{#####}',
            self::PurchaseOrder => 'BE-{YYYY}-{#####}',
            self::GoodsReceipt => 'WE-{YYYY}-{#####}',
        };
    }

    /** Bought in, not sold: purchase orders and goods receipts (E6b). */
    public function isPurchase(): bool
    {
        return $this->module() === WorkspaceModuleCode::Purchasing;
    }

    /**
     * The right an action on documents of this type needs: drafting
     * (create, edit, delete, convert), posting and sending, cancelling.
     * Purchasing drafts with purchasing.create; ordering from the supplier,
     * receiving and cancelling are purchasing.approve.
     *
     * @param 'create'|'post'|'cancel' $action
     */
    public function capability(string $action): Capability
    {
        if ($this->isPurchase()) {
            return $action === 'create' ? Capability::PurchasingCreate : Capability::PurchasingApprove;
        }

        return match ($action) {
            'create' => Capability::SalesDocumentCreate,
            'post' => Capability::SalesDocumentPost,
            'cancel' => Capability::SalesDocumentCancel,
        };
    }

    public function defaultResetPolicy(): NumberRangeResetPolicy
    {
        return NumberRangeResetPolicy::Yearly;
    }
}
