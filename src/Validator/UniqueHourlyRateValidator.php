<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\HourlyRate;
use App\Entity\WorkspaceMember;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class UniqueHourlyRateValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueHourlyRate) {
            throw new UnexpectedTypeException($constraint, UniqueHourlyRate::class);
        }
        if (!$value instanceof HourlyRate) {
            return;
        }
        $ws = (fn () => $this->workspace ?? null)->call($value);
        if ($ws === null) {
            return;
        }

        if ($value->getUser() !== null
            && $this->em->getRepository(WorkspaceMember::class)->findOneBy(['workspace' => $ws, 'user' => $value->getUser()]) === null) {
            $this->context->buildViolation($constraint->memberMessage)->atPath('user')->addViolation();
        }

        $key = self::key($value);
        foreach ($this->em->getRepository(HourlyRate::class)->findBy(['workspace' => $ws]) as $other) {
            if ($other !== $value && self::key($other) === $key) {
                $this->context->buildViolation($constraint->message)->atPath('validFrom')->addViolation();

                return;
            }
        }
    }

    private static function key(HourlyRate $r): string
    {
        return implode('|', [
            $r->getCustomer()?->getId()?->toRfc4122(),
            $r->getProject()?->getId()?->toRfc4122(),
            $r->getUser()?->getId()?->toRfc4122(),
            $r->getTypeOfWork()?->getId()?->toRfc4122(),
            $r->getValidFrom()?->format('Y-m-d'),
        ]);
    }
}
