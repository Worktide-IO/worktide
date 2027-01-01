<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * An attribute value that cannot be stored. The message is an English
 * template with parameters, translated in the validators domain like
 * constraint messages.
 */
final class AttributeValueException extends \InvalidArgumentException
{
    /** @param array<string, string> $parameters */
    public function __construct(string $template, public readonly array $parameters = [])
    {
        parent::__construct($template);
    }
}
