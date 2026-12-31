<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Workspace;
use App\Module\ModuleRegistry;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * `is_granted('module:sales', workspace)` — true when the module is enabled
 * in that workspace. Says nothing about the caller's rights; combine it with
 * a capability check. Used on write operations of RequiresModule entities,
 * where the query extension cannot help (a POST loads nothing).
 */
final class ModuleVoter extends Voter
{
    private const PREFIX = 'module:';

    public function __construct(private readonly ModuleRegistry $modules) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Workspace
            && str_starts_with($attribute, self::PREFIX)
            && WorkspaceModuleCode::tryFrom(substr($attribute, \strlen(self::PREFIX))) !== null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        \assert($subject instanceof Workspace);

        return $this->modules->isEnabled($subject, WorkspaceModuleCode::from(substr($attribute, \strlen(self::PREFIX))));
    }
}
