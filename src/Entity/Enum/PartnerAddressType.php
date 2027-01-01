<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/** What an additional partner address is used for. */
enum PartnerAddressType: string
{
    case Billing = 'billing';
    case Shipping = 'shipping';
}
