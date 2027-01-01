<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Commercial master data of a partner: VAT id well-formed, debtor/creditor
 * numbers unique in the workspace, payment terms from the same workspace.
 *
 * @see PartnerMasterDataValidator
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class PartnerMasterData extends Constraint
{
    public string $invalidVatId = 'This is not a valid VAT identification number (format or check digit).';
    public string $numberTaken = 'This number is already used by "{{ partner }}".';
    public string $foreignTerm = 'This payment term belongs to another workspace.';
    public string $inactiveTerm = 'This payment term is switched off.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
