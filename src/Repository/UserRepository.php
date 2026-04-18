<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function findByIdpId(string $idpId): ?User
    {
        return $this->findOneBy(['idpId' => $idpId]);
    }

    public function findByUsername(string $username): ?User
    {
        return $this->findOneBy(['username' => $username]);
    }

    /** @return User[] */
    public function search(string $query, int $limit = 20): array
    {
        $pattern = '%' . $query . '%';

        return $this->createQueryBuilder('u')
            ->where('u.username LIKE :q OR u.email LIKE :q OR u.firstName LIKE :q OR u.lastName LIKE :q')
            ->setParameter('q', $pattern)
            ->setMaxResults($limit)
            ->orderBy('u.username', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return User[] */
    public function findByRole(string $roleName): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM `user` WHERE JSON_CONTAINS(roles, :role)',
            ['role' => json_encode($roleName)],
        );

        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
