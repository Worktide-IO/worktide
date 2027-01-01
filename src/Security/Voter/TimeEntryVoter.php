<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Repository\ProjectShareRepository;
use App\Repository\WorkspaceMemberRepository;
use App\Security\PermissionResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Time entry access:
 *  - Author of the entry → grants depend on the `time_entry.*_own` matrix
 *    capabilities (so a workspace can revoke e.g. delete-own without
 *    touching others). Locked entries are undeletable for the author and
 *    read-only unless the author also holds `time_entry.update_others`.
 *  - Non-author with the matching `time_entry.*_others` capability → allowed.
 *  - Workspace owner short-circuits via PermissionResolver.
 *  - Billed entries, and entries on an invoice draft, are undeletable for everyone.
 *
 * Field-level rules (frozen billed entries, who may move `isLocked`) live in
 * {@see \App\EventSubscriber\TimeEntryBilledGuardListener}.
 */
final class TimeEntryVoter extends Voter
{
    public function __construct(
        private readonly WorkspaceMemberRepository $wsMembers,
        private readonly PermissionResolver $permissions,
        private readonly ProjectShareRepository $projectShares,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof TimeEntry
            && \in_array($attribute, WorktidePermission::ALL, true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        \assert($subject instanceof TimeEntry);
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $workspace = $subject->getWorkspace();
        $isOwn = $subject->getUser()->getId()?->equals($user->getId()) === true;

        // A billed entry is part of an invoice: nobody deletes it, the
        // workspace owner included. Un-bill it first (TimeEntryBilledGuardListener
        // governs that flip), then delete.
        if ($attribute === WorktidePermission::DELETE && ($subject->isBilled() || $subject->getInvoiceLine() !== null)) {
            return false;
        }

        if ($isOwn) {
            if ($attribute === WorktidePermission::DELETE && $subject->isLocked()) {
                return false;
            }
            // Locked = closed accounting period: read-only for the author
            // unless the author is a manager (e.g. the owner's own entries).
            // The guard listener enforces the same rule per field; denying
            // here gives the batch endpoint a clean "skipped" instead of a 403.
            if ($attribute === WorktidePermission::EDIT && $subject->isLocked()
                && !$this->permissions->can($user, Capability::TimeEntryUpdateOthers, $workspace)
            ) {
                return false;
            }
            return match ($attribute) {
                WorktidePermission::VIEW => true,
                WorktidePermission::EDIT => $this->permissions->can($user, Capability::TimeEntryUpdateOwn, $workspace),
                WorktidePermission::DELETE => $this->permissions->can($user, Capability::TimeEntryDeleteOwn, $workspace),
                WorktidePermission::MANAGE => true,
                default => false,
            };
        }

        $wsRole = $this->wsMembers->findOneBy([
            'workspace' => $workspace,
            'user' => $user,
            'isActive' => true,
        ])?->getRole();
        if ($wsRole === null) {
            // Cross-workspace share: a collaborator on the entry's project may
            // VIEW its time entries. Write access to other people's entries
            // stays with the host workspace (conservative).
            $project = $subject->getProject();
            if ($attribute === WorktidePermission::VIEW
                && $project !== null
                && $this->projectShares->findRoleForUser($project, $user) !== null
            ) {
                return true;
            }
            return false;
        }
        // Workspace owner can see everything; let the matrix decide for the rest.
        if ($wsRole === WorkspaceMemberRole::Owner) {
            return true;
        }
        return match ($attribute) {
            WorktidePermission::VIEW => true,
            WorktidePermission::EDIT => $this->permissions->can($user, Capability::TimeEntryUpdateOthers, $workspace),
            WorktidePermission::DELETE => $this->permissions->can($user, Capability::TimeEntryDeleteOthers, $workspace),
            WorktidePermission::MANAGE => $wsRole === WorkspaceMemberRole::Admin,
            default => false,
        };
    }
}
