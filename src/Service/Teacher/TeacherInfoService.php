<?php

namespace App\Service\Teacher;

use App\Dto\Teacher\TeacherInfoDto;
use App\Entity\Organization;
use App\Entity\Position;
use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use App\Factory\Teacher\TeacherInfoDtoFactory;
use App\Repository\InstituteRepository;
use App\Tenant\OrganizationFilterConfigurator;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use App\Repository\PositionRepository;
use App\Repository\TeacherOrganizationRepository;
use App\Repository\TeacherRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TeacherInfoService
{

    public function __construct(
        private TeacherRepository     $teacherRepository,
        private TeacherInfoDtoFactory $teacherInfoDtoFactory, private readonly TeacherOrganizationRepository $teacherOrganizationRepository, private readonly InstituteRepository $instituteRepository, private readonly PositionRepository $positionRepository, private readonly OrganizationFilterConfigurator $isolation,
    )
    {
    }

    public function service(string $email): TeacherInfoDto
    {
        $teacher = $this->teacherRepository->findOneBy(['email' => $email]);

        // ФИО, должность и места работы принадлежат человеку, а не организации:
        // в какой бы организации он ни работал сейчас, профиль у него один.
        return $this->isolation->withoutIsolation(fn () => $this->teacherInfoDtoFactory->factory($teacher));
    }

    public function update(string $email, TeacherInfoDto $dto): bool
    {
        // The account is the caller's own; the id in the payload is ignored so
        // nobody can rewrite another teacher's workplaces.
        $teacher = $this->teacherRepository->findOneBy(['email' => $email])
            ?? throw new NotFoundHttpException('Teacher not found');

        $workplaces = [];
        foreach ($dto->institutes as $institute) {
            // Институт может быть уже загружен ленивым прокси: проверять его
            // организацию нужно, пока изоляция снята, иначе прокси не инициализируется.
            $workplace = $this->isolation->withoutIsolation(function () use ($institute) {
                $found = $this->instituteRepository->find($institute->instituteId);

                return null !== $found && $found->getOrganization()->getId() === $institute->organizationId ? $found : null;
            });
            if (null === $workplace) {
                throw new UnprocessableEntityHttpException('Институт не принадлежит организации');
            }
            $position = $this->isolation->withoutIsolation(
                fn () => $this->positionOf($workplace->getOrganization(), $institute->positionId)
            );
            $workplaces[] = [$workplace, $institute->isRegular, $position];
        }

        // The name of a linked account comes from Bilimtrack at every login.
        if (null === $teacher->getBilimtrackUserId()) {
            $teacher->setFirstName($dto->firstName)
                ->setLastName($dto->lastName)
                ->setMiddleName($dto->middleName);
        }
        if (!$this->teacherRepository->save($teacher)) {
            return false;
        }

        return $this->isolation->withoutIsolation(
            fn () => $this->teacherOrganizationRepository->syncWorkplaces($teacher, $workplaces)
        );
    }

    /**
     * The position held at a workplace. It has to be one of that
     * organization's own, and may be left out only while it has none.
     */
    private function positionOf(Organization $organization, ?int $positionId): ?Position
    {
        if (!$positionId) {
            if ($this->positionRepository->findByOrganization($organization->getId())) {
                throw new UnprocessableEntityHttpException('Укажите должность для каждого места работы');
            }

            return null;
        }

        $position = $this->positionRepository->find($positionId);
        if (null === $position || $position->getOrganization()?->getId() !== $organization->getId()) {
            throw new UnprocessableEntityHttpException('Должность не принадлежит организации');
        }

        return $position;
    }
}
