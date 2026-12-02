<?php

namespace App\Repository;

use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeacherOrganization>
 *
 * @method TeacherOrganization|null find($id, $lockMode = null, $lockVersion = null)
 * @method TeacherOrganization|null findOneBy(array $criteria, array $orderBy = null)
 * @method TeacherOrganization[]    findAll()
 * @method TeacherOrganization[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class TeacherOrganizationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeacherOrganization::class);
    }

    public function deleteByTeacher(Teacher $teacher): void
    {
        $this->createQueryBuilder('to')
            ->delete()
            ->where('to.teacher = :teacher')
            ->setParameter('teacher', $teacher)
            ->getQuery()
            ->execute();
    }

    /**
     * Приводит места работы преподавателя к заданному списку, не пересоздавая
     * неизменившиеся: существующие обновляются, лишние удаляются, недостающие
     * добавляются. Всё в одной транзакции — при сбое остаётся прежний список.
     *
     * @param array<int, array{0: \App\Entity\Institute, 1: ?bool, 2: ?\App\Entity\Position}> $wanted тройки [институт, штатный, должность]
     */
    public function syncWorkplaces(Teacher $teacher, array $wanted): bool
    {
        $em = $this->getEntityManager();
        $em->beginTransaction();
        try {
            $existing = [];
            foreach ($this->findBy(['teacher' => $teacher]) as $workplace) {
                $existing[$workplace->getInstitute()->getId()] = $workplace;
            }

            foreach ($wanted as [$institute, $regular, $position]) {
                $workplace = $existing[$institute->getId()] ?? null;
                unset($existing[$institute->getId()]);
                if (null === $workplace) {
                    $workplace = (new TeacherOrganization())
                        ->setTeacher($teacher)
                        ->setOrganization($institute->getOrganization())
                        ->setInstitute($institute)
                        ->setActive(true);
                    $em->persist($workplace);
                }
                $workplace->setRegular($regular)->setPosition($position);
            }

            foreach ($existing as $removed) {
                $em->remove($removed);
            }

            $em->flush();
            $em->commit();

            return true;
        } catch (\Throwable) {
            $em->rollback();

            return false;
        }
    }

    public function save(TeacherOrganization $teacherOrganization): bool
    {
        try {
            $this->getEntityManager()->persist($teacherOrganization);
            $this->getEntityManager()->flush();
            return true;
        } catch (\Throwable $exception) {
            return false;
        }
    }

//    /**
//     * @return TeacherOrganization[] Returns an array of TeacherOrganization objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('t.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?TeacherOrganization
//    {
//        return $this->createQueryBuilder('t')
//            ->andWhere('t.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
