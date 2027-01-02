<?php

declare(strict_types=1);

namespace App\Module;

/**
 * For business documents and their lines: the row's document type decides
 * which of the {@see RequiresModule} modules must be on — purchase orders
 * and goods receipts need purchasing, the rest sales. Without it, "any of"
 * would show purchase orders in a workspace that only sells.
 *
 * The path names the type field from the root, e.g. `type` or `document.type`.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ModuleByDocumentType
{
    public function __construct(public readonly string $path) {}
}
