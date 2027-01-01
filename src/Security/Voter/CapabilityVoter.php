<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Enum\Capability;
use App\Entity\User;
use App\Entity\Workspace;
use App\Security\PermissionResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Lets security expressions ask the permission matrix directly:
 * `is_granted('workspace.manage_settings', object.getWorkspace())`.
 *
 * The attribute is a {@see Capability} value, the subject the workspace it is
 * checked in. Non-members are denied (PermissionResolver), the owner is always
 * granted. This is the building block for the ERP entities, which hang their
 * permissions on capabilities rather than on the coarse workspace roles.
 */
final class CapabilityVoter extends Voter
{
    public function __construct(private readonly PermissionResolver $permissions) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Workspace && Capability::tryFrom($attribute) !== null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        \assert($subject instanceof Workspace);
        $user = $token->getUser();

        return $user instanceof User
            && $this->permissions->can($user, Capability::from($attribute), $subject);
    }
}
