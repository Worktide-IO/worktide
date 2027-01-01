<?php

declare(strict_types=1);

namespace App\Erp\Banking;

final readonly class ParsedTransaction
{
    public function __construct(
        public \DateTimeImmutable $bookingDate,
        public ?\DateTimeImmutable $valueDate,
        /** Positive: credit. Negative: debit. */
        public int $amountMinor,
        public string $currency,
        public ?string $counterpartyName,
        public ?string $counterpartyIban,
        public ?string $remittance,
        public ?string $reference,
        public ?string $endToEndId,
        public string $fingerprint,
    ) {}
}
