<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Granular capabilities used by the permission resolver.
 *
 * NEVER rename a case value once shipped — DB rows in role_permission_overrides
 * reference these strings verbatim, and external integrations may pin to
 * specific capabilities by name.
 *
 * The split between `*_own` and `*_others` is deliberate — many roles can
 * mutate their own tracked time but not their coworkers'. When a capability
 * makes no such distinction (e.g. project archive), only one case exists.
 */
enum Capability: string
{
    // --- Workspace ----------------------------------------------------
    case WorkspaceManageSettings = 'workspace.manage_settings';
    case WorkspaceManageMembers = 'workspace.manage_members';
    case WorkspaceManageBilling = 'workspace.manage_billing';

    // --- Project ------------------------------------------------------
    case ProjectCreate = 'project.create';
    case ProjectUpdate = 'project.update';
    case ProjectArchive = 'project.archive';
    case ProjectDelete = 'project.delete';
    case ProjectManageMembers = 'project.manage_members';

    // --- Task ---------------------------------------------------------
    case TaskCreate = 'task.create';
    case TaskUpdate = 'task.update';
    case TaskAssign = 'task.assign';
    case TaskDeleteOwn = 'task.delete_own';
    case TaskDeleteOthers = 'task.delete_others';

    // --- Time tracking ------------------------------------------------
    case TimeEntryCreate = 'time_entry.create';
    case TimeEntryUpdateOwn = 'time_entry.update_own';
    case TimeEntryUpdateOthers = 'time_entry.update_others';
    case TimeEntryDeleteOwn = 'time_entry.delete_own';
    case TimeEntryDeleteOthers = 'time_entry.delete_others';
    // Toggling the "billed" flag on one's OWN entries is split out from
    // update_own so a workspace can keep self-service time editing while
    // reserving the accounting-relevant billed status for finance/admins.
    case TimeEntryToggleBilledOwn = 'time_entry.toggle_billed_own';

    // --- ERP (docs/erp-plan.md) ----------------------------------------
    // Only effective in workspaces that have the matching module enabled.
    // Drafting is everyday work; anything that becomes legally binding or
    // touches money and stock corrections is reserved for admins by default.
    case CatalogManage = 'catalog.manage';                  // articles, their attribute values, prices
    case CatalogManageAttributes = 'catalog.manage_attributes'; // attribute schema: attributes, options, sets (erp-plan 2.7)
    case SalesDocumentCreate = 'sales_document.create';     // quotes, orders, invoices as drafts
    case SalesDocumentPost = 'sales_document.post';         // finalise (book) and send — immutable afterwards (GoBD)
    case SalesDocumentCancel = 'sales_document.cancel';     // cancellation invoices, credit notes
    case IncomingInvoiceCapture = 'incoming_invoice.capture'; // see and import incoming e-invoices, assign the supplier
    case IncomingInvoiceApprove = 'incoming_invoice.approve'; // release or reject them (four-eyes with capture)
    case HourlyRateManage = 'hourly_rate.manage';           // see and maintain hourly rates (internal prices)
    case BillingRunExecute = 'billing_run.execute';         // bill time and subscriptions into draft invoices, roll runs back
    case PaymentManage = 'payment.manage';                  // incoming payments, bank import, dunning
    case AccountingExport = 'accounting.export';            // DATEV / Lexoffice hand-over
    case InventoryBook = 'inventory.book';                  // goods receipt, delivery, transfer
    case InventoryAdjust = 'inventory.adjust';              // stocktaking and corrections
    case PurchasingCreate = 'purchasing.create';            // purchase orders as drafts
    case PurchasingApprove = 'purchasing.approve';          // release purchase orders to suppliers
    case CommerceManage = 'commerce.manage';                // sales channels, listings, mappings

    // --- Acquisition (leads) ------------------------------------------
    // Working the pipeline — create leads, document contacts, move stages,
    // maintain contacts and next steps — is everyday sales work, so it is
    // granted to members by default. Deleting a lead (and its history) is
    // split out. Configuring the stages themselves stays a workspace setting.
    case LeadUpdate = 'lead.update';
    case LeadDelete = 'lead.delete';

    // --- Files & comments --------------------------------------------
    case FileUpload = 'file.upload';
    case FileDeleteOthers = 'file.delete_others';
    case CommentCreate = 'comment.create';
    case CommentDeleteOthers = 'comment.delete_others';

    // --- Documents ----------------------------------------------------
    case DocumentCreate = 'document.create';
    case DocumentDeleteOthers = 'document.delete_others';

    // --- Automation / integrations ------------------------------------
    case AutomationManage = 'automation.manage';
    case WebhookManage = 'webhook.manage';
    case ReportsView = 'reports.view';

    // --- Trash -----------------------------------------------------------
    case TrashRestore = 'trash.restore';  // list and restore soft-deleted records of the workspace
}
