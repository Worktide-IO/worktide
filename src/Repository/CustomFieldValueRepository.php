<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CustomFieldDefinition;
use App\Entity\CustomFieldValue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CustomFieldValue>
 */
class CustomFieldValueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomFieldValue::class);
    }

    /** Number of stored values for a field definition, across all targets. */
    public function countForDefinition(CustomFieldDefinition $definition): int
    {
        return (int) $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->andWhere('v.definition = :d')
            ->setParameter('d', $definition)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
