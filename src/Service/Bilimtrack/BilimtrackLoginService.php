<?php

namespace App\Service\Bilimtrack;

use App\Entity\Teacher;
use App\Exception\BilimtrackLoginDenied;
use App\Exception\BilimtrackUnavailable;
use App\Repository\BilimtrackLinkRequestRepository;
use App\Repository\InstituteRepository;
use App\Repository\OrganizationRepository;
use App\Repository\TeacherRepository;
use App\Tenant\OrganizationFilterConfigurator;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds the account of a person who came from Bilimtrack.
 *
 * Accounts are matched by the Bilimtrack user id and nothing else. A similar
 * name or email only means that a human has to decide: guessing would hand one
 * teacher's awards to another.
 */
class BilimtrackLoginService
{
    public function __construct(
        private readonly TeacherRepository               $teacherRepository,
        private readonly BilimtrackLinkRequestRepository $linkRequestRepository,
        private readonly OrganizationRepository          $organizationRepository,
        private readonly InstituteRepository             $instituteRepository,
        private readonly EntityManagerInterface          $entityManager,
        private readonly OrganizationFilterConfigurator  $isolation,
    )
    {
    }

    /**
     * @throws BilimtrackLoginDenied
     * @throws BilimtrackUnavailable
     */
    public function login(BilimtrackProfile $p): Teacher
    {
        return $this->isolation->withoutIsolation(function () use ($p) {
            $teacher = $this->linkedTo($p->userId);
            if (null !== $teacher) {
                $this->refresh($teacher, $p);
                $this->entityManager->flush();
                // Submitted while the link was being made: nothing to decide any more.
                $this->linkRequestRepository->removeFor([$p->userId]);

                return $teacher;
            }

            if (!$p->isTeacher) {
                throw BilimtrackLoginDenied::notTeacher();
            }

            if ([] !== $this->similarAccounts($p, $this->teacherRepository->findUnlinkedIdentities())) {
                $this->linkRequestRepository->submit($p);

                throw BilimtrackLoginDenied::linkReview();
            }

            return $this->createTeacher($p);
        });
    }

    /**
     * Creates the account without looking for similar ones.
     *
     * @throws BilimtrackUnavailable
     */
    public function createTeacher(BilimtrackProfile $p): Teacher
    {
        $emailIsFree = '' !== $p->email && !$this->emailIsUsed($p->email);
        $teacher = (new Teacher())
            ->setEmail($emailIsFree ? $p->email : sprintf('bilimtrack-%d@users.invalid', $p->userId))
            ->setRoles(['ROLE_TEACHER'])
            ->setBilimtrackUserId($p->userId);
        $this->refresh($teacher, $p);

        try {
            $this->entityManager->wrapInTransaction(function () use ($teacher, $p) {
                $this->entityManager->persist($teacher);
                $this->linkRequestRepository->removeFor([$p->userId]);
            });
        } catch (UniqueConstraintViolationException) {
            // Two first logins at once: the other one has created the account.
            // The failed flush closed the entity manager, which still reads.
            // Otherwise it is the email that was taken meanwhile; the original
            // error quotes it and must not reach the log.
            return $this->linkedTo($p->userId)
                ?? throw new BilimtrackUnavailable('The email was taken while the account was being created.');
        }

        return $teacher;
    }

    /**
     * Organizations Bilimtrack knows the teacher works at and where they have
     * no workplace here yet, in this application's ids.
     *
     * @return array<int, array{organizationId: int, instituteId: int|null}>
     */
    public function pendingWorkplaces(Teacher $teacher): array
    {
        return $this->isolation->withoutIsolation(function () use ($teacher) {
            $present = [];
            foreach ($teacher->getTeacherOrganizations() as $workplace) {
                $present[$workplace->getOrganization()->getId()] = true;
            }

            $pending = [];
            foreach ($teacher->getBilimtrackWorkplaces() ?? [] as $workplace) {
                $organization = $this->organizationRepository->findOneBy(['bilimtrackId' => $workplace['organizationId']]);
                if (null === $organization || isset($present[$organization->getId()])) {
                    continue;
                }

                $institute = null === $workplace['academicUnitId'] ? null : $this->instituteRepository->findOneBy([
                    'bilimtrackUnitId' => $workplace['academicUnitId'],
                    'organization' => $organization,
                ]);
                // There is one workplace per organization, so several units of
                // one are offered as the first that is known here.
                $pending[$organization->getId()] ??= $institute?->getId();
            }

            return array_map(
                static fn (int $organizationId, ?int $instituteId) => ['organizationId' => $organizationId, 'instituteId' => $instituteId],
                array_keys($pending),
                $pending
            );
        });
    }

    /**
     * Accounts that may belong to the person: the same email or the same name.
     *
     * @template T of array{email: string, lastName: string|null, firstName: string|null, ...}
     *
     * @param array<int, T> $accounts see TeacherRepository::findUnlinkedIdentities()
     *
     * @return list<T>
     */
    public function similarAccounts(BilimtrackProfile $p, array $accounts): array
    {
        $email = mb_strtolower($p->email);
        $name = NameKey::of($p->lastName, $p->firstName);

        $similar = [];
        foreach ($accounts as $account) {
            $last = $account['lastName'] ?? '';
            $first = $account['firstName'] ?? '';
            if (
                ('' !== $email && mb_strtolower(trim($account['email'])) === $email)
                || ('' !== $name && in_array($name, [NameKey::of($last, $first), NameKey::of($first, $last)], true))
            ) {
                $similar[] = $account;
            }
        }

        return $similar;
    }

    private function linkedTo(int $bilimtrackUserId): ?Teacher
    {
        return $this->teacherRepository->findOneBy(['bilimtrackUserId' => $bilimtrackUserId]);
    }

    private function refresh(Teacher $teacher, BilimtrackProfile $p): void
    {
        if ('' !== $p->lastName) {
            $teacher->setLastName($p->lastName);
        }
        if ('' !== $p->firstName) {
            $teacher->setFirstName($p->firstName);
        }
        if ('' !== $p->middleName) {
            $teacher->setMiddleName($p->middleName);
        }
        $teacher->setBilimtrackWorkplaces($p->workplaces);
    }

    private function emailIsUsed(string $email): bool
    {
        return null !== $this->teacherRepository->createQueryBuilder('teacher')
            ->select('teacher.id')
            ->where('LOWER(teacher.email) = :email')
            ->setParameter('email', mb_strtolower($email))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
