<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/** Sales' own estimate of what an account is worth — distinct from the agent's fitScore. */
enum LeadPotential: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
