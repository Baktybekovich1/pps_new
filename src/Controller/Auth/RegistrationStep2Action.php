<?php

namespace App\Controller\Auth;

use App\Dto\Institute\InstituteInTeacherDto;
use App\Dto\Teacher\TeacherInfoDto;
use App\Entity\Teacher;
use App\Model\Step2Request;
use App\Service\Teacher\TeacherInfoService;
use App\Tenant\OrganizationFilterConfigurator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Первое заполнение профиля. Сохраняет так же, как и редактирование профиля
 * в кабинете, — через TeacherInfoService, чтобы правила не расходились.
 */
class RegistrationStep2Action extends AbstractController
{
    public function __construct(
        private readonly TeacherInfoService $teacherInfoService,
        private readonly OrganizationFilterConfigurator $isolation,
    ) {}

    #[Route('/api/me/registration-step2', name: 'me_registration_step2', methods: ['PUT'])]
    public function __invoke(
        #[CurrentUser] Teacher $teacher,
        #[MapRequestPayload] Step2Request $dto
    ): Response {
        $info = new TeacherInfoDto(
            (int) $teacher->getId(),
            $dto->firstName,
            $dto->lastName,
            $dto->middleName ?? '',
            $teacher->getEmail(),
            $dto->positionId,
            array_map(
                static fn ($wp) => new InstituteInTeacherDto($wp->organizationId, '', $wp->instituteId, '', $wp->regular),
                $dto->workplaces
            ),
        );

        if (!$this->teacherInfoService->update($teacher->getUserIdentifier(), $info)) {
            return $this->json(['error' => 'Не удалось сохранить профиль'], 500);
        }

        // Места работы в других организациях тоже входят в ответ.
        return $this->isolation->withoutIsolation(
            fn () => $this->json($teacher, 200, [], ['groups' => 'teacher:read'])
        );
    }
}
