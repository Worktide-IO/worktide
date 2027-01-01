<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * How money came in or went out (erp-plan 2.6, E4). NEVER rename a case value.
 *
 * `offset` is no money at all: it settles a credit note against an invoice
 * of the same customer (Verrechnung), so its amount is zero.
 */
enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case DirectDebit = 'direct_debit';
    case Cash = 'cash';
    case Card = 'card';
    case PayPal = 'paypal';
    case Offset = 'offset';
    case Other = 'other';
}
