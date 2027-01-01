<?php

declare(strict_types=1);

namespace App\Entity\Enum;

/** `item` carries quantity, price and tax; `text` is a heading or note between items. */
enum BusinessDocumentLineType: string
{
    case Item = 'item';
    case Text = 'text';
}
