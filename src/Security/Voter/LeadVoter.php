<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Enum\Capability;
use App\Entity\Lead;
use App\Entity\User;
use App\Security\PermissionResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Lead access is driven by the permission matrix, not by the workspace role
 * directly, because sales work is done by ordinary members:
 *  VIEW   = VIEW on the lead's workspace (active member)
 *  EDIT   = `lead.update` (members by default) — also covers documenting
 *           contacts, moving stages and maintaining the lead's contacts
 *  DELETE = `lead.delete` (admins by default)
 *  MANAGE = EDIT
 *
 * PermissionResolver already answers false for non-members, so a foreign
 * workspace's lead is never editable, and the owner is always allowed.
 * Lead-owned records (LeadContact, LeadActivity) vote through their lead.
 */
final class LeadVoter extends Voter
{
    public function __construct(
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly PermissionResolver $permissions,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Lead
            && \in_array($attribute, WorktidePermission::ALL, true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        \assert($subject instanceof Lead);
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        try {
            $workspace = $subject->getWorkspace();
        } catch (\Error) {
            // A POST body without a workspace leaves the typed property
            // uninitialised: no workspace, no grant (403, not a 500).
            return false;
        }

        return match ($attribute) {
            WorktidePermission::VIEW => $this->decisions->decide($token, [WorktidePermission::VIEW], $workspace),
            WorktidePermission::EDIT, WorktidePermission::MANAGE => $this->permissions->can($user, Capability::LeadUpdate, $workspace),
            WorktidePermission::DELETE => $this->permissions->can($user, Capability::LeadDelete, $workspace),
            default => false,
        };
    }
}
