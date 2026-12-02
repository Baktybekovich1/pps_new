<?php

namespace App\Controller\Organization;

use App\Repository\PositionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PositionsAction extends AbstractController
{
    // orgId makes OrganizationFilterConfigurator answer about the organization
    // in the URL: a teacher picks positions in organizations they are only
    // about to join.
    #[Route('/api/organizations/{orgId}/positions', name: 'organization_positions', methods: ['GET'])]
    public function __invoke(int $orgId, PositionRepository $positions): Response
    {
        return $this->json($positions->findByOrganization($orgId), 200, [], ['groups' => 'position:read']);
    }
}
