<?php

namespace App\Controller\Admin;

use App\Dto\Admin\UserRolesDto;
use App\Service\Bilimtrack\LinkRequestService;
use App\Tenant\OrganizationContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/link-requests')]
class AdminLinkRequestsController extends AbstractController
{
    public function __construct(private readonly LinkRequestService $linkRequestService)
    {
    }

    #[Route('', name: 'api_admin_link_requests_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        if (!$this->isGranted(OrganizationContext::ROLE_CROSS_ORGANIZATION)) {
            return $this->json(['error' => 'Доступно только суперадминистратору.'], 403);
        }

        return $this->json($this->linkRequestService->list());
    }

    #[Route('/{id}/resolve', name: 'api_admin_link_requests_resolve', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function resolve(int $id, Request $request): Response
    {
        if (!$this->isGranted(OrganizationContext::ROLE_CROSS_ORGANIZATION)) {
            return $this->json(['error' => 'Доступно только суперадминистратору.'], 403);
        }

        // Null creates an account, so an absent key must not pass for it.
        $body = json_decode($request->getContent(), true);
        $teacherId = is_array($body) && array_key_exists('teacherId', $body) ? $body['teacherId'] : false;
        if (null !== $teacherId && !UserRolesDto::isId($teacherId)) {
            return $this->json(['error' => 'Выберите аккаунт или создание нового.'], 422);
        }

        try {
            $this->linkRequestService->resolve($id, $teacherId);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
