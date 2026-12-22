<?php

namespace App\Repository;

use App\Entity\InstituteQuestionSubtitle;
use App\Tenant\OrganizationOwnedRepositoryTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<InstituteQuestionSubtitle>
 *
 * @method InstituteQuestionSubtitle|null find($id, $lockMode = null, $lockVersion = null)
 * @method InstituteQuestionSubtitle|null findOneBy(array $criteria, array $orderBy = null)
 * @method InstituteQuestionSubtitle[]    findAll()
 * @method InstituteQuestionSubtitle[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class InstituteQuestionSubtitleRepository extends ServiceEntityRepository
{
    use OrganizationOwnedRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InstituteQuestionSubtitle::class);
    }

//    /**
//     * @return InstituteQuestionSubtitle[] Returns an array of InstituteQuestionSubtitle objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('i')
//            ->andWhere('i.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('i.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?InstituteQuestionSubtitle
//    {
//        return $this->createQueryBuilder('i')
//            ->andWhere('i.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }

    public function save(InstituteQuestionSubtitle $subtitleRepository): bool
    {
        try {
            $this->getEntityManager()->persist($subtitleRepository);
            $this->getEntityManager()->flush();
            return true;
        } catch (\Throwable $exception) {
            return false;
        }
    }

    public function remove(InstituteQuestionSubtitle $subtitleRepository): bool
    {
        try {
            $this->getEntityManager()->remove($subtitleRepository);
            $this->getEntityManager()->flush();
            return true;
        } catch (\Throwable $exception) {
            return false;
        }
    }
}
