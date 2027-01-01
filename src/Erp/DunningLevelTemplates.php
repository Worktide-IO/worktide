<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * The three levels a workspace starts with (E4c). Fees follow common German
 * practice for B2B/B2C alike: a friendly reminder without fee, then flat
 * fees covering postage and handling — not the § 288 Abs. 5 BGB lump sum,
 * which is a claim the seller decides on case by case.
 */
final class DunningLevelTemplates
{
    /** @return list<array{level: int, name: string, daysAfter: int, feeMinor: int, paymentDays: int, introText: string}> */
    public static function all(): array
    {
        return [
            [
                'level' => 1,
                'name' => 'Zahlungserinnerung',
                'daysAfter' => 7,
                'feeMinor' => 0,
                'paymentDays' => 7,
                'introText' => "Guten Tag,\n\nsicher ist es Ihrer Aufmerksamkeit entgangen: Unsere Rechnung {invoice} vom {invoiceDate} war am {dueDate} fällig und ist noch nicht vollständig beglichen.\n\nBitte überweisen Sie den offenen Betrag bis zum {deadline}. Sollte sich Ihre Zahlung mit diesem Schreiben überschnitten haben, betrachten Sie es bitte als gegenstandslos.",
            ],
            [
                'level' => 2,
                'name' => '1. Mahnung',
                'daysAfter' => 7,
                'feeMinor' => 500,
                'paymentDays' => 7,
                'introText' => "Guten Tag,\n\nauf unsere Zahlungserinnerung zur Rechnung {invoice} vom {invoiceDate} haben wir bisher keinen Zahlungseingang feststellen können.\n\nBitte überweisen Sie den offenen Betrag zuzüglich Mahngebühr bis zum {deadline}.",
            ],
            [
                'level' => 3,
                'name' => '2. Mahnung',
                'daysAfter' => 7,
                'feeMinor' => 1000,
                'paymentDays' => 7,
                'introText' => "Guten Tag,\n\ntrotz Erinnerung und Mahnung ist unsere Rechnung {invoice} vom {invoiceDate} weiterhin offen.\n\nBitte überweisen Sie den Gesamtbetrag bis spätestens {deadline}. Andernfalls sehen wir uns gezwungen, weitere Schritte einzuleiten.",
            ],
        ];
    }
}
