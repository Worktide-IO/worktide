<?php

declare(strict_types=1);

namespace App\Erp\Sales;

/**
 * A document action that the rules refuse (missing seller details, nothing
 * open to convert …). English template + parameters, translated in the
 * validators domain by the controller; `conflict` marks a state problem
 * (409) rather than missing input (422).
 */
final class DocumentRuleException extends \DomainException
{
    /** @param array<string, string> $parameters */
    public function __construct(string $template, public readonly array $parameters = [], public readonly bool $conflict = false)
    {
        parent::__construct($template);
    }
}
