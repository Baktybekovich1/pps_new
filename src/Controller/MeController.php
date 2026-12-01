<?php

namespace App\Controller;

use App\Entity\Teacher;
use App\Tenant\OrganizationFilterConfigurator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class MeController extends AbstractController
{
    #[Route('/api/me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ?Teacher $teacher, OrganizationFilterConfigurator $isolation): Response
    {
        if (!$teacher) {
            return $this->json(['error' => 'Unauthorized'], 401);
        }

        // Профиль не зависит от выбранной организации: места работы в других
        // организациях тоже должны читаться, иначе профиль выглядит пустым.
        return $isolation->withoutIsolation(
            fn () => $this->json($teacher, 200, [], ['groups' => 'teacher:read'])
        );
    }
}
