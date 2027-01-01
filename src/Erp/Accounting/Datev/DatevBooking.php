<?php

declare(strict_types=1);

namespace App\Erp\Accounting\Datev;

/** One line of the booking batch; amount always positive, direction in `debit` (seen from `account`). */
final readonly class DatevBooking
{
    public function __construct(
        public int $amountMinor,
        public bool $debit,
        public string $currency,
        public string $account,
        public string $contraAccount,
        public \DateTimeImmutable $date,
        public string $reference,
        public string $text,
        public ?string $buKey = null,
        public ?string $documentGuid = null,
        public ?\DateTimeImmutable $dueDate = null,
        public ?\DateTimeImmutable $serviceDate = null,
    ) {}
}
