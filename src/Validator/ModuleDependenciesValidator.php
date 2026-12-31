<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\WorkspaceModule;
use App\Repository\WorkspaceModuleRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ModuleDependenciesValidator extends ConstraintValidator
{
    public function __construct(private readonly WorkspaceModuleRepository $modules) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ModuleDependencies) {
            throw new UnexpectedTypeException($constraint, ModuleDependencies::class);
        }
        if (!$value instanceof WorkspaceModule) {
            return;
        }
        try {
            $workspace = $value->getWorkspace();
            $code = $value->getCode();
        } catch (\Error) {
            // Missing workspace/code: the NotNull/type layer reports that.
            return;
        }

        // Every other module that is on right now. This row is excluded by
        // code so a PATCH sees the state it is about to produce.
        $others = array_values(array_filter(
            $this->modules->enabledCodes($workspace),
            static fn (WorkspaceModuleCode $c) => $c !== $code,
        ));

        if ($value->isEnabled()) {
            foreach ($code->requires() as $required) {
                if (!\in_array($required, $others, true)) {
                    $this->context->buildViolation($constraint->missingMessage)
                        ->setParameter('{{ module }}', $code->value)
                        ->setParameter('{{ required }}', $required->value)
                        ->atPath('enabled')
                        ->addViolation();
                }
            }

            return;
        }

        foreach ($code->requiredBy() as $dependent) {
            if (\in_array($dependent, $others, true)) {
                $this->context->buildViolation($constraint->inUseMessage)
                    ->setParameter('{{ module }}', $code->value)
                    ->setParameter('{{ dependent }}', $dependent->value)
                    ->atPath('enabled')
                    ->addViolation();
            }
        }
    }
}
