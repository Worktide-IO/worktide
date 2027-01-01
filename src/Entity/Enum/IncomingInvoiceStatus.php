<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * Lifecycle of an incoming e-invoice.
 *
 *   received  imported from the inbox or an upload, waiting for review
 *   approved  checked and released for payment/booking (four-eyes: capture
 *             and approval are separate capabilities)
 *   rejected  not ours, wrong or a duplicate — kept, never deleted (GoBD)
 */
enum IncomingInvoiceStatus: string
{
    case Received = 'received';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
