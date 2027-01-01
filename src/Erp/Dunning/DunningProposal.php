<?php

declare(strict_types=1);

namespace App\Erp\Dunning;

use App\Entity\BusinessDocument;
use App\Entity\DunningLevel;

final readonly class DunningProposal
{
    public function __construct(
        public BusinessDocument $invoice,
        public DunningLevel $level,
        public int $daysOverdue,
        public ?BusinessDocument $draft,
    ) {}
}
