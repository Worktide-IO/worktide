<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/** Role a {@see \App\Entity\LeadContact} plays in the account's buying decision. */
enum LeadBuyingRole: string
{
    case DecisionMaker = 'decision_maker'; // Entscheider:in
    case CoDecider = 'co_decider';         // Mitentscheider:in
    case Champion = 'champion';            // Fürsprecher:in
    case Influencer = 'influencer';        // Beeinflusser:in, z. B. Planer
    case User = 'user';                    // Anwender:in
    case Other = 'other';
}
