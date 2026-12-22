<?php

namespace App\Controller;

use App\Entity\Teacher;
use App\Tenant\OrganizationContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class GetRoleController extends AbstractController
{
    public function __construct(
        private readonly OrganizationContext $organizationContext,
    ) {
    }

    #[Route('/api/get/role', name: 'app_get_role', methods: ['GET'])]
    public function index(#[CurrentUser] ?Teacher $teacher): JsonResponse
    {
        if (!$teacher) {
            return $this->json(['role' => 'visitor']);
        }

        // Highest first. Admin rights depend on the organization the caller acts
        // for, so they are asked for rather than read from the account.
        $stored = $teacher->getRoles();
        $roles = array_keys(array_filter([
            'admin' => $this->isGranted('ROLE_ADMIN'),
            'director' => in_array('ROLE_DIRECTOR', $stored, true),
            'expert' => in_array('ROLE_EXPERT', $stored, true),
            'teacher' => in_array('ROLE_TEACHER', $stored, true),
        ]));

        // The organization the caller acts for — named by the X-Organization-Id
        // header, or implied by a single membership — and the ones they may
        // switch to. Null means nothing is chosen yet.
        $organization = $this->organizationContext->get();
        $describe = static fn ($o) => ['id' => $o->getId(), 'name' => $o->getName(), 'type' => $o->getType()];

        return $this->json([
            'role' => $roles[0] ?? 'visitor',
            'roles' => $roles,
            'isSuperAdmin' => $this->organizationContext->isCrossOrganization(),
            'organization' => null === $organization ? null : $describe($organization),
            'organizations' => array_values(array_map($describe, $this->organizationContext->available())),
        ]);
    }
}
