<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WorkspaceModule> */
final class WorkspaceModuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkspaceModule::class);
    }

    /** @return list<WorkspaceModuleCode> */
    public function enabledCodes(Workspace $workspace): array
    {
        return array_map(
            static fn (WorkspaceModule $m) => $m->getCode(),
            $this->findBy(['workspace' => $workspace, 'enabled' => true]),
        );
    }
}
