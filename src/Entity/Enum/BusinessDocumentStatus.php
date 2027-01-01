<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Lifecycle of a business document (erp-plan 2.3).
 *
 *   draft     freely editable, no number, deletable
 *   posted    numbered and frozen (GoBD): content and lines never change again
 *   cancelled a posted document that was revoked — an invoice by a posted
 *             cancellation document, a quote/order/delivery note by marking it
 */
enum BusinessDocumentStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
}
