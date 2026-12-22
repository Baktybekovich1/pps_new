<?php

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\QuestionTitle;
use App\Entity\Stage;
use App\Entity\Teacher;
use App\Entity\Years;
use App\Tenant\OrganizationContext;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;


class TeacherRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Teacher::class);
    }

    /**
     * A teacher belongs to an organization through a workplace there; the
     * account itself is shared. Null means every teacher, for a super admin.
     *
     * @return Teacher[]
     */
    public function findWorkingFor(?Organization $organization): array
    {
        $qb = $this->createQueryBuilder('teacher')->orderBy('teacher.lastName');
        if (null !== $organization) {
            $qb->where('teacher.id IN (
                    SELECT IDENTITY(workplace.teacher) FROM App\Entity\TeacherOrganization workplace
                    WHERE workplace.organization = :organization
                )')
                ->setParameter('organization', $organization);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * What a person coming from Bilimtrack is compared with.
     *
     * @return array<int, array{id: int, email: string, lastName: string|null, firstName: string|null, middleName: string|null}>
     */
    public function findUnlinkedIdentities(): array
    {
        return $this->createQueryBuilder('teacher')
            ->select('teacher.id', 'teacher.email', 'teacher.lastName', 'teacher.firstName', 'teacher.middleName')
            ->where('teacher.bilimtrackUserId IS NULL')
            ->orderBy('teacher.id')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @param int[] $teacherIds
     *
     * @return array<int, int> number of answers by teacher id, without the zeros
     */
    public function countAnswers(array $teacherIds): array
    {
        $rows = $this->createQueryBuilder('teacher')
            ->select('teacher.id', 'COUNT(answer.id) AS answers')
            ->innerJoin('teacher.teacherAnswers', 'answer')
            ->where('teacher.id IN (:ids)')
            ->setParameter('ids', $teacherIds)
            ->groupBy('teacher.id')
            ->getQuery()
            ->getArrayResult();

        return array_map('intval', array_column($rows, 'answers', 'id'));
    }

    /**
     * @param array{lastName: string|null, firstName: string|null, middleName: string|null, ...} $row
     */
    public static function fullName(array $row): string
    {
        return implode(' ', array_filter(
            [$row['lastName'], $row['firstName'], $row['middleName']],
            static fn (?string $part) => '' !== trim((string) $part)
        ));
    }

    /**
     * The account with this email whatever its case. If several differ only in
     * case, one of them has to match exactly.
     */
    public function findOneByEmailIgnoringCase(string $email): ?Teacher
    {
        $exact = $this->findOneBy(['email' => $email]);
        if (null !== $exact) {
            return $exact;
        }

        $found = $this->createQueryBuilder('teacher')
            ->where('LOWER(teacher.email) = :email')
            ->setParameter('email', mb_strtolower($email))
            ->getQuery()
            ->getResult();

        return 1 === count($found) ? $found[0] : null;
    }

    /**
     * Whether anything was ever recorded for the account or entrusted to it.
     * Workplaces do not count: people fill them in at the first login.
     */
    public function isInUse(Teacher $teacher): bool
    {
        if (in_array(OrganizationContext::ROLE_CROSS_ORGANIZATION, $teacher->getRoles(), true)) {
            return true;
        }

        // Plain SQL, because the organization filter would hide rows.
        return (bool) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM teacher_answer WHERE teacher_id = :id)
                 OR EXISTS (SELECT 1 FROM results_of_year WHERE teacher_id = :id)
                 OR EXISTS (SELECT 1 FROM director WHERE teacher_id = :id)
                 OR EXISTS (SELECT 1 FROM expert WHERE teacher_id = :id)
                 OR EXISTS (SELECT 1 FROM expert_adjustment WHERE target_teacher_id = :id)
                 OR EXISTS (SELECT 1 FROM organization_admin WHERE teacher_id = :id)',
            ['id' => $teacher->getId()]
        );
    }

    public function findOneWorkingFor(int $id, ?Organization $organization): ?Teacher
    {
        $teacher = $this->find($id);
        if (null === $teacher || null === $organization) {
            return $teacher;
        }

        foreach ($teacher->getTeacherOrganizations() as $workplace) {
            if ($workplace->getOrganization()->getId() === $organization->getId()) {
                return $teacher;
            }
        }

        return null;
    }

    public function findTeacherTitlePointsTotal(Stage $stage, Teacher $teacher, ?Years $currentYear = null): int
    {
        $qb = $this->createQueryBuilder('teacher');

        $qb
            ->select('COALESCE(SUM(subtitle.point), 0) AS points')
            ->innerJoin('teacher.teacherAnswers', 'answers')
            ->innerJoin('answers.subtitle', 'subtitle')
            ->innerJoin('subtitle.title', 'title')
            ->innerJoin('title.stage', 'stage')
            ->where('stage = :stage')
            ->andWhere('teacher = :teacher')
            ->andWhere('answers.active = true')
            ->setParameter('stage', $stage)
            ->setParameter('teacher', $teacher);

        if ($currentYear) {
            $qb->andWhere('answers.academicYear = :currentYear OR stage.isPermanent = :isPermanent')
                ->setParameter('currentYear', $currentYear)
                ->setParameter('isPermanent', true);
        }

        $points = $qb->getQuery()->getSingleScalarResult();

        return (int) $points;
    }
    public function save(Teacher $teacher): bool
        {
            try {
                $this->getEntityManager()->persist($teacher);
                $this->getEntityManager()->flush();
                return true;
            }catch (\Throwable $exception){
                return false;
            }
        }

}
