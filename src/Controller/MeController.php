<?php

namespace App\Controller;

use App\Entity\Teacher;
use App\Service\Bilimtrack\BilimtrackLoginService;
use App\Tenant\OrganizationFilterConfigurator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class MeController extends AbstractController
{
    #[Route('/api/me', methods: ['GET'])]
    public function __invoke(
        #[CurrentUser] ?Teacher $teacher,
        OrganizationFilterConfigurator $isolation,
        BilimtrackLoginService $bilimtrack,
        NormalizerInterface $normalizer,
    ): Response {
        if (!$teacher) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        // Профиль не зависит от выбранной организации: места работы в других
        // организациях тоже должны читаться, иначе профиль выглядит пустым.
        $profile = $isolation->withoutIsolation(
            fn () => $normalizer->normalize($teacher, 'json', ['groups' => 'teacher:read'])
        );

        return $this->json([
            ...$profile,
            'linked' => null !== $teacher->getBilimtrackUserId(),
            'pendingWorkplaces' => $bilimtrack->pendingWorkplaces($teacher),
        ]);
    }
}
