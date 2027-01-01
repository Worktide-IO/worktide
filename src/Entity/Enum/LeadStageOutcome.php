<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/**
 * What reaching a {@see \App\Entity\LeadPipelineStage} means, independent of
 * how a workspace names its stages. Code keys off the outcome, never the name:
 * conversion targets the won stage, progress bars count only progress stages,
 * "active pipeline" filters exclude lost and parked.
 */
enum LeadStageOutcome: string
{
    /** A step on the way: counts towards "x of n" progress. */
    case Progress = 'progress';
    /** Deal closed — the lead can be converted into a customer. */
    case Won = 'won';
    /** Declined or disqualified. */
    case Lost = 'lost';
    /** Deliberately set aside ("zurückgestellt"), may come back later. */
    case Parked = 'parked';
}
