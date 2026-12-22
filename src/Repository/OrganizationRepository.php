<?php

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\Teacher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Organization>
 *
 * @method Organization|null find($id, $lockMode = null, $lockVersion = null)
 * @method Organization|null findOneBy(array $criteria, array $orderBy = null)
 * @method Organization[]    findAll()
 * @method Organization[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class OrganizationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Organization::class);
    }

    /**
     * Organizations where someone works, or is an admin, a director or an
     * expert.
     *
     * Plain SQL on purpose: this runs before and after OrganizationFilter is
     * on and has to answer the same, and it must not load institutes or
     * experts of other organizations into memory.
     *
     * @return Organization[]
     */
    public function findActedForBy(Teacher $teacher): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT organization_id FROM teacher_organization WHERE teacher_id = :teacher
             UNION SELECT organization_id FROM organization_admin WHERE teacher_id = :teacher
             UNION SELECT organization_id FROM expert WHERE teacher_id = :teacher
             UNION SELECT i.organization_id FROM director d JOIN institute i ON i.id = d.institute_id WHERE d.teacher_id = :teacher',
            ['teacher' => $teacher->getId()]
        );

        return $this->findBy(['id' => array_filter($ids)], ['id' => 'ASC']);
    }

    /**
     * Ids of the organizations where someone is an admin, a director or an
     * expert, rather than only works.
     *
     * @return int[]
     */
    public function findIdsOfResponsible(Teacher $teacher): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT organization_id FROM organization_admin WHERE teacher_id = :teacher
             UNION SELECT organization_id FROM expert WHERE teacher_id = :teacher
             UNION SELECT i.organization_id FROM director d JOIN institute i ON i.id = d.institute_id WHERE d.teacher_id = :teacher',
            ['teacher' => $teacher->getId()]
        );
    }

//    /**
//     * @return Organization[] Returns an array of Organization objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('o')
//            ->andWhere('o.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('o.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?Organization
//    {
//        return $this->createQueryBuilder('o')
//            ->andWhere('o.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
