<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Enum\Capability;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceMember;
use App\EventSubscriber\TimeEntryBilledGuardListener;
use App\Repository\RolePermissionOverrideRepository;
use App\Repository\WorkspaceMemberRepository;
use App\Security\DefaultPermissions;
use App\Security\PermissionResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Unit coverage for the accounting guard on time entries:
 *  - self-service "billed" toggle (#114) and its default-grant matrix
 *  - billed entries are frozen until un-billed
 *  - only managers (time_entry.update_others) move isLocked
 *  - locked entries are read-only for a non-manager author
 *  - the same rules on create (prePersist)
 *
 * No database — the guard is pure decision logic over a Doctrine
 * change-set plus the injected Security + PermissionResolver. Roles drive a
 * REAL resolver through stubbed repositories (PermissionResolver is final):
 * Member = toggle_billed_own but no update_others, Guest = neither,
 * Owner/Admin = manager.
 */
final class TimeEntryBilledGuardTest extends TestCase
{
    public function testNewCapabilityDefaults(): void
    {
        // Owner + Admin inherit everything (Admin minus billing-settings).
        self::assertTrue(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Owner, Capability::TimeEntryToggleBilledOwn));
        self::assertTrue(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Admin, Capability::TimeEntryToggleBilledOwn));
        // Members may self-bill by default…
        self::assertTrue(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Member, Capability::TimeEntryToggleBilledOwn));
        // …Guests may not.
        self::assertFalse(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Guest, Capability::TimeEntryToggleBilledOwn));
        // The guard's notion of "manager".
        self::assertFalse(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Member, Capability::TimeEntryUpdateOthers));
        self::assertTrue(DefaultPermissions::isGrantedByDefault(WorkspaceMemberRole::Admin, Capability::TimeEntryUpdateOthers));
    }

    // --- billed toggle on own entries ---------------------------------

    public function testAuthorWithoutCapabilityIsDenied(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Guest)->preUpdate($this->change($entry, ['isBilled' => [false, true]]));
    }

    public function testAuthorWithCapabilityIsAllowed(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor);

        $this->guard($actor, WorkspaceMemberRole::Member)->preUpdate($this->change($entry, ['isBilled' => [false, true]]));
        $this->expectNotToPerformAssertions();
    }

    public function testNonAuthorRidesAlongOnUpdateOthers(): void
    {
        $entry = $this->entry($this->user());

        // Not the author → update_others was needed to reach this write.
        // Guest lacks toggle_billed_own, proving it isn't consulted.
        $this->guard($this->user(), WorkspaceMemberRole::Guest)->preUpdate($this->change($entry, ['isBilled' => [false, true]]));
        $this->expectNotToPerformAssertions();
    }

    // --- billed entries are frozen --------------------------------------

    /** @return iterable<string, array{array<string, array{mixed, mixed}>}> */
    public static function contentChanges(): iterable
    {
        yield 'duration' => [['durationMinutes' => [60, 90]]];
        yield 'note' => [['note' => ['alt', 'neu']]];
        yield 'billable' => [['isBillable' => [true, false]]];
        // Un-billing and editing in one go is refused: un-bill first.
        yield 'unbill + duration' => [['isBilled' => [true, false], 'durationMinutes' => [60, 90]]];
    }

    /** @param array<string, array{mixed, mixed}> $changeSet */
    #[DataProvider('contentChanges')]
    public function testBilledEntryIsFrozenEvenForTheOwner(array $changeSet): void
    {
        $author = $this->user();
        $entry = $this->entry($author, billed: !isset($changeSet['isBilled']));
        if (isset($changeSet['isBilled'])) {
            $entry->setIsBilled(false); // new value; old value comes from the change-set
        }

        $this->expectException(AccessDeniedException::class);
        $this->guard($this->user(), WorkspaceMemberRole::Owner)->preUpdate($this->change($entry, $changeSet));
    }

    public function testBilledEntryCanBeUnbilled(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor);

        $this->guard($actor, WorkspaceMemberRole::Member)
            ->preUpdate($this->change($entry, ['isBilled' => [true, false], 'updatedAt' => [new \DateTimeImmutable(), new \DateTimeImmutable()]]));
        $this->expectNotToPerformAssertions();
    }

    public function testMetaOnlyChangeOnBilledEntryIsIgnored(): void
    {
        $entry = $this->entry($this->user(), billed: true);

        (new TimeEntryBilledGuardListener($this->security($this->user()), $this->explodingResolver()))
            ->preUpdate($this->change($entry, ['version' => [1, 2]]));
        $this->expectNotToPerformAssertions();
    }

    // --- lock ---------------------------------------------------------

    public function testAuthorCannotUnlockOwnEntry(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Member)->preUpdate($this->change($entry, ['isLocked' => [true, false]]));
    }

    public function testManagerCanUnlock(): void
    {
        $entry = $this->entry($this->user(), locked: false);

        $this->guard($this->user(), WorkspaceMemberRole::Admin)->preUpdate($this->change($entry, ['isLocked' => [true, false]]));
        $this->expectNotToPerformAssertions();
    }

    public function testLockedEntryIsReadOnlyForNonManagerAuthor(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, locked: true);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Member)->preUpdate($this->change($entry, ['durationMinutes' => [60, 90]]));
    }

    public function testLockedEntryBlocksBilledToggleForNonManagerAuthor(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, locked: true);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Member)->preUpdate($this->change($entry, ['isBilled' => [false, true]]));
    }

    public function testOwnerMayEditOwnLockedEntry(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, locked: true);

        $this->guard($actor, WorkspaceMemberRole::Owner)->preUpdate($this->change($entry, ['durationMinutes' => [60, 90]]));
        $this->expectNotToPerformAssertions();
    }

    // --- create -------------------------------------------------------

    public function testAuthorCannotCreateLockedEntry(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, locked: true);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Member)->prePersist($this->persist($entry));
    }

    public function testGuestCannotCreateOwnBilledEntry(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, billed: true);

        $this->expectException(AccessDeniedException::class);
        $this->guard($actor, WorkspaceMemberRole::Guest)->prePersist($this->persist($entry));
    }

    public function testMemberCanCreateOwnBilledEntry(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor, billed: true);

        $this->guard($actor, WorkspaceMemberRole::Member)->prePersist($this->persist($entry));
        $this->expectNotToPerformAssertions();
    }

    public function testPlainCreateNeverConsultsPermissions(): void
    {
        $entry = $this->entry($this->user());

        (new TimeEntryBilledGuardListener($this->security($this->user()), $this->explodingResolver()))
            ->prePersist($this->persist($entry));
        $this->expectNotToPerformAssertions();
    }

    // --- system writes / unrelated changes ------------------------------

    public function testUnauthenticatedSystemWriteIsAllowed(): void
    {
        $entry = $this->entry($this->user(), locked: true, billed: true);
        $guard = new TimeEntryBilledGuardListener($this->security(null), $this->explodingResolver());

        // Auto-lock command, awork import: no user, no permission lookup.
        $guard->preUpdate($this->change($entry, ['isLocked' => [false, true], 'durationMinutes' => [60, 90]]));
        $guard->prePersist($this->persist($entry));
        $this->expectNotToPerformAssertions();
    }

    public function testUnrelatedFieldChangeIsIgnored(): void
    {
        $actor = $this->user();
        $entry = $this->entry($actor);

        // A note edit on an open entry must not touch the permission machinery.
        (new TimeEntryBilledGuardListener($this->security($actor), $this->explodingResolver()))
            ->preUpdate($this->change($entry, ['note' => ['alt', 'neu']]));
        $this->expectNotToPerformAssertions();
    }

    // --- helpers ------------------------------------------------------

    private function guard(User $actor, WorkspaceMemberRole $role): TimeEntryBilledGuardListener
    {
        $wsMembers = $this->createStub(WorkspaceMemberRepository::class);
        $wsMembers->method('findOneBy')->willReturn((new WorkspaceMember())->setRole($role));
        $overrides = $this->createStub(RolePermissionOverrideRepository::class);
        $overrides->method('findOverride')->willReturn(null);

        return new TimeEntryBilledGuardListener($this->security($actor), new PermissionResolver($wsMembers, $overrides));
    }

    private function security(?User $actor): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($actor);

        return $security;
    }

    private function explodingResolver(): PermissionResolver
    {
        $wsMembers = $this->createStub(WorkspaceMemberRepository::class);
        $wsMembers->method('findOneBy')->willThrowException(
            new \LogicException('PermissionResolver must not be consulted here'),
        );

        return new PermissionResolver($wsMembers, $this->createStub(RolePermissionOverrideRepository::class));
    }

    /** @param array<string, array{mixed, mixed}> $changeSet */
    private function change(TimeEntry $entry, array $changeSet): PreUpdateEventArgs
    {
        return new PreUpdateEventArgs($entry, $this->createStub(EntityManagerInterface::class), $changeSet);
    }

    private function persist(TimeEntry $entry): PrePersistEventArgs
    {
        return new PrePersistEventArgs($entry, $this->createStub(EntityManagerInterface::class));
    }

    private function user(): User
    {
        $u = new User();
        $ref = new \ReflectionProperty($u, 'id');
        $ref->setValue($u, Uuid::v7());

        return $u;
    }

    private function entry(User $author, bool $locked = false, bool $billed = false): TimeEntry
    {
        $entry = (new TimeEntry())
            ->setUser($author)
            ->setIsLocked($locked)
            ->setIsBilled($billed);
        $entry->setWorkspace(new Workspace());

        return $entry;
    }
}
