<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Customer;
use App\Entity\PaymentTerm;
use App\Erp\VatId;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Checks only what changes in this write. Partners come from lexoffice, awork
 * and CSV imports with VAT ids and numbers Worktide never validated; checking
 * everything on every save would make a partner with an old duplicate number
 * uneditable until someone cleans up data they did not touch. New partners
 * count as "everything changed".
 */
final class PartnerMasterDataValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PartnerMasterData) {
            throw new UnexpectedTypeException($constraint, PartnerMasterData::class);
        }
        if (!$value instanceof Customer) {
            return;
        }
        $original = $this->em->getUnitOfWork()->getOriginalEntityData($value);
        $changed = static fn (string $field, mixed $now): bool => $original === [] || ($original[$field] ?? null) !== $now;

        $vatId = $value->getVatId();
        if ($vatId !== null && $changed('vatId', $vatId) && !VatId::isValid($vatId)) {
            $this->context->buildViolation($constraint->invalidVatId)->atPath('vatId')->addViolation();
        }

        foreach (['customerNumber' => $value->getCustomerNumber(), 'supplierNumber' => $value->getSupplierNumber()] as $field => $number) {
            if ($number === null || !$changed($field, $number)) {
                continue;
            }
            $other = $this->em->createQueryBuilder()
                ->select('c')
                ->from(Customer::class, 'c')
                ->where('c.workspace = :ws')
                ->andWhere(sprintf('c.%s = :number', $field))
                ->andWhere('c.deletedAt IS NULL')
                ->setParameter('ws', $value->getWorkspace())
                ->setParameter('number', $number)
                ->setMaxResults(2)
                ->getQuery()
                ->getResult();
            foreach ($other as $partner) {
                if ($partner !== $value) {
                    $this->context->buildViolation($constraint->numberTaken)
                        ->setParameter('{{ partner }}', $partner->getName())
                        ->atPath($field)
                        ->addViolation();
                    break;
                }
            }
        }

        foreach (['paymentTerm' => $value->getPaymentTerm(), 'supplierPaymentTerm' => $value->getSupplierPaymentTerm()] as $field => $term) {
            if (!$term instanceof PaymentTerm || !$changed($field, $term)) {
                continue;
            }
            // A user in two workspaces could reference a term of the other one.
            if ($term->getWorkspace() !== $value->getWorkspace()) {
                $this->context->buildViolation($constraint->foreignTerm)->atPath($field)->addViolation();
            } elseif (!$term->isActive()) {
                $this->context->buildViolation($constraint->inactiveTerm)->atPath($field)->addViolation();
            }
        }
    }
}
