<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Enum\LeadStageOutcome;
use App\Entity\LeadPipelineStage;
use App\Entity\Workspace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LeadPipelineStage>
 */
class LeadPipelineStageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LeadPipelineStage::class);
    }

    /** @return list<LeadPipelineStage> ordered by position */
    public function findOrdered(Workspace $workspace): array
    {
        return $this->findBy(['workspace' => $workspace], ['position' => 'ASC']);
    }

    public function findDefault(Workspace $workspace): ?LeadPipelineStage
    {
        return $this->findOneBy(['workspace' => $workspace, 'isDefault' => true]);
    }

    /** The first stage (by position) with the given outcome, e.g. where conversion lands. */
    public function findFirstByOutcome(Workspace $workspace, LeadStageOutcome $outcome): ?LeadPipelineStage
    {
        return $this->findOneBy(['workspace' => $workspace, 'outcome' => $outcome], ['position' => 'ASC']);
    }
}
