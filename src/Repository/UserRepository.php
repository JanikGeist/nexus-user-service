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

    /**
     * One page of users ordered by username, optionally narrowed by a search over
     * username, email and names.
     *
     * @return array{items: User[], total: int}
     */
    public function findPage(string $search, int $page, int $pageSize): array
    {
        $qb = $this->createQueryBuilder('u');
        if ($search !== '') {
            $qb->where('u.username LIKE :q OR u.email LIKE :q OR u.firstName LIKE :q OR u.lastName LIKE :q')
                ->setParameter('q', '%' . addcslashes($search, '%_\\') . '%');
        }

        $total = (int) (clone $qb)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();
        $items = $qb->orderBy('u.username', 'ASC')
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Returns all users who have any of the given roles stored in their roles JSON column.
     *
     * @param  string[] $roleNames
     * @return User[]
     */
    public function findByRoles(array $roleNames): array
    {
        if (empty($roleNames)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();

        $conditions = implode(' OR ', array_map(
            fn (int $i) => "JSON_CONTAINS(roles, :role{$i})",
            array_keys($roleNames),
        ));

        $params = [];
        foreach (array_values($roleNames) as $i => $role) {
            $params["role{$i}"] = json_encode($role);
        }

        $ids = $conn->fetchFirstColumn("SELECT id FROM `user` WHERE {$conditions}", $params);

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
