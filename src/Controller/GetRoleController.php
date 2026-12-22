<?php

namespace App\Controller;

use App\Entity\Teacher;
use App\Repository\DirectorRepository;
use App\Repository\ExpertRepository;
use App\Repository\OrganizationRepository;
use App\Tenant\OrganizationContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class GetRoleController extends AbstractController
{
    public function __construct(
        private readonly OrganizationContext $organizationContext,
        private readonly OrganizationRepository $organizationRepository,
        private readonly DirectorRepository $directorRepository,
        private readonly ExpertRepository $expertRepository,
    ) {
    }

    #[Route('/api/get/role', name: 'app_get_role', methods: ['GET'])]
    public function index(#[CurrentUser] ?Teacher $teacher): JsonResponse
    {
        if (!$teacher) {
            return $this->json(['role' => 'visitor']);
        }

        // Highest first. All but the teacher are held in an organization, so
        // each is listed only where its pages would open: both lookups are
        // limited to the organization the caller acts for.
        $stored = $teacher->getRoles();
        $roles = array_keys(array_filter([
            'admin' => $this->isGranted('ROLE_ADMIN'),
            'director' => in_array('ROLE_DIRECTOR', $stored, true)
                && null !== $this->directorRepository->findOneByTeacherInOrganization($teacher),
            'expert' => in_array('ROLE_EXPERT', $stored, true)
                && null !== $this->expertRepository->findOneBy(['teacher' => $teacher]),
            'teacher' => in_array('ROLE_TEACHER', $stored, true),
        ])) ?: ['teacher']; // e.g. a director elsewhere, with no other role stored

        // The organization the caller acts for — named by the X-Organization-Id
        // header, or implied by a single membership — and the ones they may
        // switch to. Null means nothing is chosen yet.
        $organization = $this->organizationContext->get();
        // The site opens the first one by default: let it be where the caller
        // has a cabinet of their own. The sort keeps the order otherwise.
        $organizations = $this->organizationContext->available();
        $responsibleFor = $this->organizationRepository->findIdsOfResponsible($teacher);
        usort($organizations, static fn ($a, $b) => in_array($b->getId(), $responsibleFor, true) <=> in_array($a->getId(), $responsibleFor, true));

        $describe = static fn ($o) => ['id' => $o->getId(), 'name' => $o->getName(), 'type' => $o->getType()];

        return $this->json([
            'role' => $roles[0],
            'roles' => $roles,
            'isSuperAdmin' => $this->organizationContext->isCrossOrganization(),
            'organization' => null === $organization ? null : $describe($organization),
            'organizations' => array_map($describe, $organizations),
        ]);
    }
}
