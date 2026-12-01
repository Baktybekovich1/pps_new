<?php

namespace App\Controller;

use App\Dto\UserAccount\UserAwardsGetDto;
use App\Dto\UserAccount\UserResearchGetDto;
use App\Dto\UserInfoGetDto;
use App\Repository\TeacherRepository;
use App\Repository\TeacherAnswerRepository;
use App\Repository\ExpertAdjustmentRepository;
use App\Repository\YearsRepository;
use App\Tenant\OrganizationContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class UserAccountController extends AbstractController
{
    public function __construct(
        private readonly TeacherRepository                    $teacherRepository,
        private readonly TeacherAnswerRepository              $teacherAnswerRepository,
        private readonly ExpertAdjustmentRepository           $expertAdjustmentRepository,
        private readonly YearsRepository                      $yearsRepository,
        private readonly OrganizationContext                  $organizationContext,
    )
    {
    }

    /**
     * A teacher's awards exist only inside an organization, so the profile is
     * shown for the organization in the URL, or for the one the signed-in
     * viewer acts for.
     */
    #[Route('api/user/account/{id}', name: 'app_user_account', methods: ['GET'])]
    #[Route('api/organizations/{orgId}/user/account/{id}', name: 'app_organization_user_account', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $id = $request->get('id');
        $yearId = $request->query->getInt('yearId') ?: null;
        $selectedYear = $yearId ? $this->yearsRepository->find($yearId) : $this->yearsRepository->findCurrentYear();
        $teacher = $this->teacherRepository->find($id);
        if ($teacher) {
            $organization = $this->organizationContext->get();
            $memberships = $teacher->getTeacherOrganizations();
            $firstOrg = $memberships->findFirst(
                static fn ($key, $membership) => $membership->getOrganization()->getId() === $organization?->getId()
            );
            // Без выбранной организации (суперадмин) подойдёт любое место работы;
            // иначе институт из чужой организации показывать нельзя.
            if (null === $firstOrg && null === $organization) {
                $firstOrg = $memberships->first() ?: null;
            }
            $info = new UserInfoGetDto(
                $teacher->getId(),
                (string)$teacher,
                $firstOrg ? $firstOrg->getInstitute()->getName() : 'N/A',
                $teacher->getPosition() ? $teacher->getPosition()->getName() : 'N/A',
                (string)$firstOrg?->getRegular(),
                $teacher->getEmail()
            );

            $teacherAnswers = $this->teacherAnswerRepository->findByTeacherAndYear($teacher, $selectedYear);
            $awards = [];
            foreach ($teacherAnswers as $answer) {
                $awards[] = new UserAwardsGetDto(
                    $answer->getId(),
                    $answer->getSubtitle()->getTitle()->getName() . ': ' . $answer->getSubtitle()->getName(),
                    $answer->getLink() ?? '',
                    (string)$answer->getSubtitle()->getTitle()->getStage()->getId(),
                    $answer->isActive() ? 'active' : 'freeze',
                    $answer->getSubtitle()->getTitle()->getStage()->getName()
                );
            }

            return $this->json([
                'userInfo' => $info,
                'userAwards' => $awards,
                'userResearch' => [],
                'userInnovative' => [],
                'userSocial' => [],
                'expertAdjustments' => array_map(fn($a) => [
                    'id' => $a->getId(),
                    'points' => $a->getPoints(),
                    'reason' => $a->getReason(),
                    'expertName' => $a->getExpert()->getJobTitle(),
                    'createdAt' => $a->getCreatedAt()->format('Y-m-d'),
                    'isActive' => $a->isActive()
                ], $this->expertAdjustmentRepository->findActiveByTeacherAndYear($teacher, $selectedYear))
            ]);
        }

        return $this->json('Преподаватель не найден', 404);
    }
}
