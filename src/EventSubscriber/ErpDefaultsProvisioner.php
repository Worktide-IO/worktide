<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\NumberRange;
use App\Entity\TaxCode;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\TaxCodeTemplates;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * When a module goes on, creates what it cannot work without: number ranges
 * for its document types and — for sales — the DE/AT/CH tax code templates.
 *
 * Idempotent: only what is missing is created, so switching a module off and
 * on again keeps the workspace's own changes. Runs in the same flush as the
 * toggle, so a module is never on without its ranges.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class ErpDefaultsProvisioner
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $turnedOn = [];
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof WorkspaceModule && $entity->isEnabled()) {
                $turnedOn[] = $entity;
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof WorkspaceModule && ($uow->getEntityChangeSet($entity)['enabled'][1] ?? null) === true) {
                $turnedOn[] = $entity;
            }
        }

        foreach ($turnedOn as $module) {
            $workspace = $module->getWorkspace();
            foreach (BusinessDocumentType::cases() as $type) {
                if ($type->module() === $module->getCode()) {
                    $this->ensureNumberRange($em, $workspace, $type);
                }
            }
            if ($module->getCode() === WorkspaceModuleCode::Sales) {
                $this->ensureTaxCodes($em, $workspace);
            }
        }
    }

    private function ensureNumberRange(EntityManagerInterface $em, Workspace $workspace, BusinessDocumentType $type): void
    {
        if ($em->getRepository(NumberRange::class)->findOneBy(['workspace' => $workspace, 'documentType' => $type]) !== null) {
            return;
        }
        $range = (new NumberRange())
            ->setDocumentType($type)
            ->setPattern($type->defaultPattern())
            ->setResetPolicy($type->defaultResetPolicy());
        $range->setWorkspace($workspace);
        $this->schedule($em, $range);
    }

    private function ensureTaxCodes(EntityManagerInterface $em, Workspace $workspace): void
    {
        $existing = array_map(
            static fn (TaxCode $c) => $c->getCode(),
            $em->getRepository(TaxCode::class)->findBy(['workspace' => $workspace]),
        );
        foreach (TaxCodeTemplates::all() as $position => $template) {
            if (\in_array($template['code'], $existing, true)) {
                continue;
            }
            $code = (new TaxCode())
                ->setCode($template['code'])
                ->setName($template['name'])
                ->setCountry($template['country'])
                ->setCategory($template['category'])
                ->setRatePercent($template['rate'])
                ->setValidFrom($template['validFrom'] !== null ? new \DateTimeImmutable($template['validFrom']) : null)
                ->setPosition($position);
            $code->setWorkspace($workspace);
            $this->schedule($em, $code);
        }
    }

    /** Persisting inside onFlush needs an explicit change-set computation, or the row is skipped. */
    private function schedule(EntityManagerInterface $em, object $entity): void
    {
        $em->persist($entity);
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata($entity::class), $entity);
    }
}
