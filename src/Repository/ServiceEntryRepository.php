<?php

namespace App\Repository;

use App\Entity\ServiceEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ServiceEntry>
 */
class ServiceEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ServiceEntry::class);
    }

    /**
     * @return ServiceEntry[]
     */
    public function findAccessibleByRoles(array $roles): array
    {
        return $this->createQueryBuilder('se')
            ->where('se.minRole IN (:roles)')
            ->setParameter('roles', $roles)
            ->orderBy('se.label', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
