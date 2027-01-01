<?php

declare(strict_types=1);

namespace App\Erp\Banking;

final readonly class ParsedStatement
{
    /** @param list<ParsedTransaction> $transactions */
    public function __construct(
        public string $format,
        public ?string $messageId,
        public ?string $accountIban,
        public ?string $currency,
        public ?\DateTimeImmutable $fromDate,
        public ?\DateTimeImmutable $toDate,
        public array $transactions,
    ) {}
}
