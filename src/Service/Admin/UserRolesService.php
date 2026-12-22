<?php

namespace App\Service\Admin;

use App\Dto\Admin\UserRolesDto;
use App\Entity\Director;
use App\Entity\Expert;
use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use App\Repository\DirectorRepository;
use App\Repository\ExpertAdjustmentRepository;
use App\Repository\ExpertRepository;
use App\Repository\InstituteRepository;
use App\Repository\OrganizationAdminRepository;
use App\Repository\OrganizationRepository;
use App\Repository\TeacherRepository;
use App\Tenant\OrganizationContext;
use App\Tenant\OrganizationFilterConfigurator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Lists people with their roles and replaces all roles of one person at once.
 *
 * For super admins only, so it looks across organizations whichever one is
 * chosen. The exceptions carry messages for the user.
 */
class UserRolesService
{
    public const PAGE_SIZE = 50;

    public function __construct(
        private readonly EntityManagerInterface         $entityManager,
        private readonly TeacherRepository              $teacherRepository,
        private readonly OrganizationRepository         $organizationRepository,
        private readonly InstituteRepository            $instituteRepository,
        private readonly OrganizationAdminRepository    $organizationAdminRepository,
        private readonly DirectorRepository             $directorRepository,
        private readonly ExpertRepository               $expertRepository,
        private readonly ExpertAdjustmentRepository     $adjustmentRepository,
        private readonly OrganizationFilterConfigurator $isolation,
    )
    {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(string $search, ?int $organizationId, int $page): array
    {
        return $this->isolation->withoutIsolation(function () use ($search, $organizationId, $page) {
            $teachers = $this->teacherRepository->createQueryBuilder('teacher');
            foreach (preg_split('/\s+/u', $search, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $i => $word) {
                $teachers
                    ->andWhere("LOWER(CONCAT(
                        COALESCE(teacher.lastName, ''), ' ', COALESCE(teacher.firstName, ''), ' ',
                        COALESCE(teacher.middleName, ''), ' ', teacher.email
                    )) LIKE LOWER(:word$i)")
                    ->setParameter("word$i", '%'.addcslashes($word, '\\%_').'%');
            }
            if (null !== $organizationId) {
                $teachers
                    ->andWhere('teacher.id IN (
                        SELECT IDENTITY(workplace.teacher) FROM '.TeacherOrganization::class.' workplace
                        WHERE workplace.organization = :organization
                    )')
                    ->setParameter('organization', $organizationId);
            }

            $total = (clone $teachers)->select('COUNT(teacher.id)')->getQuery()->getSingleScalarResult();
            $teachers
                ->orderBy('teacher.lastName')
                ->addOrderBy('teacher.firstName')
                ->addOrderBy('teacher.id')
                ->setFirstResult(($page - 1) * self::PAGE_SIZE)
                ->setMaxResults(self::PAGE_SIZE);

            return ['items' => $this->describe($teachers), 'total' => (int) $total];
        });
    }

    /**
     * @return array<string, mixed> the updated item of the list
     */
    public function update(int $teacherId, UserRolesDto $roles, Teacher $actor): array
    {
        return $this->isolation->withoutIsolation(function () use ($teacherId, $roles, $actor) {
            $this->entityManager->wrapInTransaction(fn () => $this->apply($teacherId, $roles, $actor));

            return $this->describe(
                $this->teacherRepository->createQueryBuilder('teacher')
                    ->where('teacher.id = :id')
                    ->setParameter('id', $teacherId)
            )[0];
        });
    }

    private function apply(int $teacherId, UserRolesDto $roles, Teacher $actor): void
    {
        // Saves that touch the same people wait for each other and start from
        // what the previous one has left. Locked in id order, so that two super
        // admins editing one another do not deadlock.
        $stored = $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT id, roles FROM teacher WHERE id IN (:ids) ORDER BY id FOR UPDATE',
            ['ids' => [$teacherId, $actor->getId()]],
            ['ids' => ArrayParameterType::INTEGER]
        );
        // The access check ran before the lock: the actor may have been demoted since.
        if (!in_array(OrganizationContext::ROLE_CROSS_ORGANIZATION, json_decode($stored[$actor->getId()] ?? '[]', true), true)) {
            throw new AccessDeniedHttpException('Доступно только суперадминистратору.');
        }
        if (!isset($stored[$teacherId])) {
            throw new NotFoundHttpException('Пользователь не найден.');
        }
        $teacher = $this->teacherRepository->find($teacherId);
        $this->entityManager->refresh($teacher);

        if ($teacher->getId() === $actor->getId() && !$roles->isSuperAdmin) {
            throw new UnprocessableEntityHttpException('Нельзя снять роль суперадминистратора с себя.');
        }

        $workplaces = [];
        foreach ($teacher->getTeacherOrganizations() as $workplace) {
            $workplaces[$workplace->getOrganization()->getId()] = true;
        }

        $this->applyAdmin($teacher, $roles->adminOrganizationIds);
        $this->applyDirector($teacher, $roles->directorInstituteIds, $workplaces);
        $this->applyExpert($teacher, $roles->expert, $workplaces);

        // The stored roles follow the rows. An admin is only a row.
        $teacher->removeRole('ROLE_ADMIN');
        foreach ([
            OrganizationContext::ROLE_CROSS_ORGANIZATION => $roles->isSuperAdmin,
            'ROLE_DIRECTOR' => [] !== $roles->directorInstituteIds,
            'ROLE_EXPERT' => null !== $roles->expert,
        ] as $role => $held) {
            $held ? $teacher->addRole($role) : $teacher->removeRole($role);
        }
    }

    /**
     * An admin does not have to work in the organization.
     *
     * @param int[] $organizationIds
     */
    private function applyAdmin(Teacher $teacher, array $organizationIds): void
    {
        $missing = array_flip($organizationIds);
        foreach ($this->organizationAdminRepository->findBy(['teacher' => $teacher]) as $admin) {
            $id = $admin->getOrganization()->getId();
            if (!isset($missing[$id])) {
                $this->entityManager->remove($admin);
            }
            unset($missing[$id]);
        }

        foreach (array_keys($missing) as $id) {
            $this->entityManager->persist(new OrganizationAdmin($teacher, $this->organization($id)));
        }
    }

    /**
     * @param int[]            $instituteIds
     * @param array<int, true> $workplaces organizations the person works in
     */
    private function applyDirector(Teacher $teacher, array $instituteIds, array $workplaces): void
    {
        $missing = array_flip($instituteIds);
        foreach ($this->directorRepository->findBy(['teacher' => $teacher]) as $director) {
            $id = $director->getInstitute()->getId();
            if (!in_array($id, $instituteIds, true)) {
                $this->entityManager->remove($director);
            }
            unset($missing[$id]);
        }

        foreach (array_keys($missing) as $id) {
            $institute = $this->instituteRepository->find($id);
            if (!$institute instanceof Institute) {
                throw new UnprocessableEntityHttpException('Подразделение не найдено.');
            }
            if (!isset($workplaces[$institute->getOrganization()?->getId()])) {
                throw new UnprocessableEntityHttpException(sprintf('Нельзя назначить руководителем «%s»: человек не работает в этой организации.', $institute->getName()));
            }
            $this->entityManager->persist((new Director())->setInstitute($institute)->setTeacher($teacher));
        }
    }

    /**
     * @param array{organizationId: int|null, jobTitle: string}|null $wanted
     * @param array<int, true>                                       $workplaces organizations the person works in
     */
    private function applyExpert(Teacher $teacher, ?array $wanted, array $workplaces): void
    {
        // The lock keeps new adjustments out until the end of the transaction.
        $this->entityManager->getConnection()->executeQuery('SELECT id FROM expert WHERE teacher_id = ? FOR UPDATE', [$teacher->getId()]);
        $expert = $this->expertRepository->findOneBy(['teacher' => $teacher]);

        if (null !== $expert && null !== $wanted && $expert->getOrganization()?->getId() === $wanted['organizationId']) {
            $expert->setJobTitle($wanted['jobTitle']);

            return;
        }

        // Adjustments are part of the rating and would be deleted with the
        // expert, or left in an organization that does not see the expert.
        if (null !== $expert && $this->adjustmentRepository->count(['expert' => $expert]) > 0) {
            throw new UnprocessableEntityHttpException('У эксперта есть корректировки баллов, поэтому снять его или перевести в другую организацию нельзя.');
        }

        if (null === $wanted) {
            if (null !== $expert) {
                $this->entityManager->remove($expert);
            }

            return;
        }

        if (null === $wanted['organizationId']) {
            throw new UnprocessableEntityHttpException('Укажите организацию эксперта.');
        }
        $organization = $this->organization($wanted['organizationId']);
        if (!isset($workplaces[$organization->getId()])) {
            throw new UnprocessableEntityHttpException(sprintf('Нельзя назначить экспертом в «%s»: человек не работает в этой организации.', $organization->getName()));
        }
        $expert ??= (new Expert())->setTeacher($teacher);
        $this->entityManager->persist($expert->setOrganization($organization)->setJobTitle($wanted['jobTitle']));
    }

    private function organization(int $id): Organization
    {
        return $this->organizationRepository->find($id)
            ?? throw new UnprocessableEntityHttpException('Организация не найдена.');
    }

    /**
     * What the accounts allow beyond being a teacher, in words for the user.
     *
     * @param int[] $teacherIds
     *
     * @return array<int, string[]> by teacher id, without those who have nothing
     */
    public function rights(array $teacherIds): array
    {
        return $this->isolation->withoutIsolation(function () use ($teacherIds) {
            $rights = [];
            $people = $this->teacherRepository->createQueryBuilder('teacher')
                ->select('teacher.id', 'teacher.roles')
                ->where('teacher.id IN (:ids)')
                ->setParameter('ids', $teacherIds)
                ->getQuery()
                ->getArrayResult();
            foreach ($people as $person) {
                if (in_array(OrganizationContext::ROLE_CROSS_ORGANIZATION, $person['roles'], true)) {
                    $rights[$person['id']][] = 'Суперадмин';
                }
            }
            foreach ($this->rowsOf(OrganizationAdmin::class, $teacherIds, 'organization.name', 'JOIN row.organization organization', 'organization.id') as $row) {
                $rights[$row['teacherId']][] = 'Админ: '.$row['name'];
            }
            foreach ($this->rowsOf(Director::class, $teacherIds, 'institute.name AS unit, organization.name', 'JOIN row.institute institute LEFT JOIN institute.organization organization', 'institute.id') as $row) {
                $rights[$row['teacherId']][] = 'Директор: '.implode(', ', array_filter([$row['unit'], $row['name']]));
            }
            foreach ($this->rowsOf(Expert::class, $teacherIds, 'organization.name', 'LEFT JOIN row.organization organization', 'row.id') as $row) {
                $rights[$row['teacherId']][] = null === $row['name'] ? 'Эксперт' : 'Эксперт: '.$row['name'];
            }

            // Nothing in the table forbids the same appointment twice.
            return array_map(static fn (array $labels) => array_values(array_unique($labels)), $rights);
        });
    }

    /**
     * One query per kind of role, however many people there are.
     *
     * @return array<int, array<string, mixed>>
     */
    private function describe(QueryBuilder $teachers): array
    {
        $people = $teachers
            ->select('teacher.id', 'teacher.lastName', 'teacher.firstName', 'teacher.middleName', 'teacher.email', 'teacher.roles', 'teacher.bilimtrackUserId')
            ->getQuery()
            ->getArrayResult();
        $ids = array_column($people, 'id');

        $organizations = [];
        foreach ($this->rowsOf(TeacherOrganization::class, $ids, 'organization.id, organization.name', 'JOIN row.organization organization', 'organization.id') as $row) {
            $organizations[$row['teacherId']][] = ['id' => $row['id'], 'name' => $row['name']];
        }
        $admins = [];
        foreach ($this->rowsOf(OrganizationAdmin::class, $ids, 'IDENTITY(row.organization) AS id', '', 'row.organization') as $row) {
            $admins[$row['teacherId']][] = (int) $row['id'];
        }
        $directors = [];
        foreach ($this->rowsOf(Director::class, $ids, 'IDENTITY(row.institute) AS id', '', 'row.institute') as $row) {
            $directors[$row['teacherId']][] = (int) $row['id'];
        }
        $experts = [];
        foreach ($this->rowsOf(Expert::class, $ids, 'IDENTITY(row.organization) AS id, row.jobTitle', '', 'row.id') as $row) {
            $experts[$row['teacherId']] = [
                'organizationId' => null === $row['id'] ? null : (int) $row['id'],
                'jobTitle' => $row['jobTitle'],
            ];
        }

        return array_map(static fn (array $person) => [
            'id' => $person['id'],
            'fullName' => TeacherRepository::fullName($person),
            'email' => $person['email'],
            'linked' => null !== $person['bilimtrackUserId'],
            'organizations' => $organizations[$person['id']] ?? [],
            'isSuperAdmin' => in_array(OrganizationContext::ROLE_CROSS_ORGANIZATION, $person['roles'], true),
            'adminOrganizationIds' => $admins[$person['id']] ?? [],
            // Nothing in the table forbids the same appointment twice.
            'directorInstituteIds' => array_values(array_unique($directors[$person['id']] ?? [])),
            'expert' => $experts[$person['id']] ?? null,
        ], $people);
    }

    /**
     * @param class-string $class an entity with a teacher
     * @param int[]        $teacherIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsOf(string $class, array $teacherIds, string $select, string $join, string $order): array
    {
        return $this->entityManager
            ->createQuery("SELECT IDENTITY(row.teacher) AS teacherId, $select FROM $class row $join WHERE row.teacher IN (:ids) ORDER BY $order")
            ->setParameter('ids', $teacherIds)
            ->getArrayResult();
    }
}
