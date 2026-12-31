<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/** When a number range starts again at its start number. */
enum NumberRangeResetPolicy: string
{
    case Never = 'never';
    case Yearly = 'yearly';
    case Monthly = 'monthly';

    /** Key of the counting period a document date falls into ('' = one endless period). */
    public function periodKey(\DateTimeInterface $date): string
    {
        return match ($this) {
            self::Never => '',
            self::Yearly => $date->format('Y'),
            self::Monthly => $date->format('Y-m'),
        };
    }
}
