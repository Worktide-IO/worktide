<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Enum\Capability;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Security\PermissionResolver;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Field-level guard for the accounting state of a {@see TimeEntry}:
 * `isBilled` (invoice sent) and `isLocked` (closed accounting period).
 *
 * The API Platform `Post`/`Patch` operations and the batch endpoint only
 * check the EDIT voter, which sees the whole object but not the change-set.
 * This listener sees exactly which fields move, and it runs for every write
 * path (generic POST/PATCH, BatchOperationsController, services), so the
 * rules live here:
 *
 *  1. Billed entries are frozen. While `isBilled` is (or was, before this
 *     change) true, nothing but `isBilled` itself — and `isLocked`, rule 2 —
 *     may change. Correcting a billed entry means un-billing it first, as a
 *     separate, deliberate step. Applies to everyone, managers included.
 *     1b. An entry on an invoice line (billing run, E3) is frozen the same
 *     way, isBilled included: it is released by removing it from the
 *     draft or by cancelling the invoice.
 *  2. Only managers move `isLocked`, on create as well as on update.
 *     "Manager" = holds `time_entry.update_others` (owner/admin by default).
 *     Without this an author could PATCH `isLocked=false` and reopen a
 *     closed period.
 *  3. A locked entry is read-only for its author unless that author is a
 *     manager (the workspace owner editing their own entries).
 *  4. An author flips `isBilled` on their own entry — also when creating it
 *     already billed — only with `time_entry.toggle_billed_own`.
 *     Non-authors already needed `update_others` to reach the write.
 *
 * No authenticated user → system/CLI write (auto-lock command, awork
 * import, a future billing run). Those are trusted and pass through.
 *
 * Throwing {@see AccessDeniedException} during flush bubbles up to the
 * Symfony firewall, which maps it to a 403 just like a voter denial.
 */
#[AsDoctrineListener(event: Events::preUpdate, priority: -40)]
#[AsDoctrineListener(event: Events::prePersist, priority: -40)]
final class TimeEntryBilledGuardListener
{
    /**
     * Bookkeeping columns that change on every write and say nothing about
     * the entry's content. `invoiceLine` is set only by the billing run
     * (not writable through the API).
     */
    private const META_FIELDS = ['updatedAt', 'version', 'updatedByUser', 'invoiceLine'];

    public function __construct(
        private readonly Security $security,
        private readonly PermissionResolver $permissions,
    ) {}

    public function prePersist(PrePersistEventArgs $event): void
    {
        $entity = $event->getObject();
        if (!$entity instanceof TimeEntry || (!$entity->isBilled() && !$entity->isLocked())) {
            return;
        }
        $actor = $this->actor();
        if ($actor === null) {
            return;
        }

        if ($entity->isLocked() && !$this->isManager($actor, $entity)) {
            throw new AccessDeniedException('Only managers may create locked time entries.');
        }
        if ($entity->isBilled() && $this->isOwn($actor, $entity)
            && !$this->permissions->can($actor, Capability::TimeEntryToggleBilledOwn, $entity->getWorkspace())
        ) {
            throw new AccessDeniedException('You may not create billed time entries in this workspace.');
        }
    }

    public function preUpdate(PreUpdateEventArgs $event): void
    {
        $entity = $event->getObject();
        if (!$entity instanceof TimeEntry) {
            return;
        }
        $changed = array_diff(array_keys($event->getEntityChangeSet()), self::META_FIELDS);
        if ($changed === []) {
            return;
        }
        $actor = $this->actor();
        if ($actor === null) {
            return;
        }

        $wasBilled = $event->hasChangedField('isBilled')
            ? (bool) $event->getOldValue('isBilled')
            : $entity->isBilled();
        $wasLocked = $event->hasChangedField('isLocked')
            ? (bool) $event->getOldValue('isLocked')
            : $entity->isLocked();

        // Rule 1 — billed entries are frozen.
        if ($wasBilled && array_diff($changed, ['isBilled', 'isLocked']) !== []) {
            throw new AccessDeniedException('Billed time entries cannot be changed. Reset the billed status first.');
        }

        // Rule 1b — an entry on an invoice is reserved for it: changing it
        // would make the invoice wrong. isLocked may still move.
        if ($entity->getInvoiceLine() !== null && array_diff($changed, ['isLocked']) !== []) {
            throw new AccessDeniedException('This time entry is on an invoice. Remove it from the invoice draft (or cancel the invoice) to change it.');
        }

        $isManager = null;
        $manager = function () use (&$isManager, $actor, $entity): bool {
            return $isManager ??= $this->isManager($actor, $entity);
        };

        // Rule 2 — only managers move the lock.
        if (\in_array('isLocked', $changed, true) && !$manager()) {
            throw new AccessDeniedException('Only managers may lock or unlock time entries.');
        }

        if (!$this->isOwn($actor, $entity)) {
            return;
        }

        // Rule 3 — a locked entry is read-only for its author.
        if ($wasLocked && !$manager()) {
            throw new AccessDeniedException('Locked time entries cannot be changed.');
        }

        // Rule 4 — self-billing needs its own capability.
        if (\in_array('isBilled', $changed, true)
            && !$this->permissions->can($actor, Capability::TimeEntryToggleBilledOwn, $entity->getWorkspace())
        ) {
            throw new AccessDeniedException('You may not change the billed status of your time entries in this workspace.');
        }
    }

    private function actor(): ?User
    {
        $actor = $this->security->getUser();

        return $actor instanceof User ? $actor : null;
    }

    private function isOwn(User $actor, TimeEntry $entity): bool
    {
        return $entity->getUser()->getId()?->equals($actor->getId()) === true;
    }

    private function isManager(User $actor, TimeEntry $entity): bool
    {
        return $this->permissions->can($actor, Capability::TimeEntryUpdateOthers, $entity->getWorkspace());
    }
}
