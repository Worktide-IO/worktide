<?php

declare(strict_types=1);

namespace App\Tests\Security\Voter;

use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceMember;
use App\Repository\ProjectShareRepository;
use App\Repository\RolePermissionOverrideRepository;
use App\Repository\WorkspaceMemberRepository;
use App\Security\PermissionResolver;
use App\Security\Voter\TimeEntryVoter;
use App\Security\Voter\WorktidePermission;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Accounting-state rules of the time-entry voter: billed entries are
 * undeletable for everyone, locked entries are undeletable and read-only for
 * a non-manager author.
 */
final class TimeEntryVoterTest extends TestCase
{
    private const GRANTED = VoterInterface::ACCESS_GRANTED;
    private const DENIED = VoterInterface::ACCESS_DENIED;

    public function testOpenOwnEntryIsEditableAndDeletableForMember(): void
    {
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::EDIT));
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::DELETE));
    }

    public function testBilledEntryIsUndeletableForEveryone(): void
    {
        foreach ([WorkspaceMemberRole::Member, WorkspaceMemberRole::Admin, WorkspaceMemberRole::Owner] as $role) {
            foreach ([true, false] as $own) {
                self::assertSame(
                    self::DENIED,
                    $this->vote($role, own: $own, attribute: WorktidePermission::DELETE, billed: true),
                    \sprintf('%s, own=%s', $role->value, $own ? 'yes' : 'no'),
                );
            }
        }
    }

    public function testBilledEntryStaysEditableSoItCanBeUnbilled(): void
    {
        // EDIT must pass — the PATCH that resets isBilled needs it. The
        // guard listener freezes every other field.
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::EDIT, billed: true));
    }

    public function testLockedOwnEntryIsReadOnlyForMember(): void
    {
        self::assertSame(self::DENIED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::EDIT, locked: true));
        self::assertSame(self::DENIED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::DELETE, locked: true));
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Member, own: true, attribute: WorktidePermission::VIEW, locked: true));
    }

    public function testLockedOwnEntryIsEditableForAdmin(): void
    {
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Admin, own: true, attribute: WorktidePermission::EDIT, locked: true));
    }

    public function testAdminMayEditOthersLockedEntry(): void
    {
        self::assertSame(self::GRANTED, $this->vote(WorkspaceMemberRole::Admin, own: false, attribute: WorktidePermission::EDIT, locked: true));
    }

    private function vote(
        WorkspaceMemberRole $role,
        bool $own,
        string $attribute,
        bool $locked = false,
        bool $billed = false,
    ): int {
        $wsMembers = $this->createStub(WorkspaceMemberRepository::class);
        $wsMembers->method('findOneBy')->willReturn((new WorkspaceMember())->setRole($role));
        $overrides = $this->createStub(RolePermissionOverrideRepository::class);
        $overrides->method('findOverride')->willReturn(null);
        $projectShares = $this->createStub(ProjectShareRepository::class);
        $projectShares->method('findRoleForUser')->willReturn(null);

        $actor = $this->user();
        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($actor);

        $entry = (new TimeEntry())
            ->setUser($own ? $actor : $this->user())
            ->setIsLocked($locked)
            ->setIsBilled($billed);
        $entry->setWorkspace(new Workspace());

        $voter = new TimeEntryVoter($wsMembers, new PermissionResolver($wsMembers, $overrides), $projectShares);

        return $voter->vote($token, $entry, [$attribute]);
    }

    private function user(): User
    {
        $u = new User();
        $ref = new \ReflectionProperty($u, 'id');
        $ref->setValue($u, Uuid::v7());

        return $u;
    }
}
