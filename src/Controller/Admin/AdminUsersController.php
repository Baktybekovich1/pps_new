<?php

namespace App\Controller\Admin;

use App\Dto\Admin\UserRolesDto;
use App\Entity\Teacher;
use App\Service\Admin\UserRolesService;
use App\Tenant\OrganizationContext;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/users')]
class AdminUsersController extends AbstractController
{
    public function __construct(private readonly UserRolesService $userRolesService)
    {
    }

    #[Route('', name: 'api_admin_users_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        if (!$this->isGranted(OrganizationContext::ROLE_CROSS_ORGANIZATION)) {
            return $this->json(['error' => 'Доступно только суперадминистратору.'], 403);
        }

        $query = $request->query->all();
        $positive = static fn (string $name) => filter_var(
            $query[$name] ?? null,
            \FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 2147483647], 'flags' => \FILTER_NULL_ON_FAILURE]
        );

        // Ignoring a broken filter would show everyone as if they matched.
        $organizationId = $positive('organizationId');
        if (null === $organizationId && '' !== ($query['organizationId'] ?? '')) {
            return $this->json(['error' => 'Неверная организация.'], 422);
        }

        return $this->json($this->userRolesService->list(
            (string) $request->query->get('search'),
            $organizationId,
            $positive('page') ?? 1,
        ));
    }

    #[Route('/{id}/roles', name: 'api_admin_users_roles', requirements: ['id' => '\d{1,9}'], methods: ['PUT'])]
    public function roles(int $id, Request $request, #[CurrentUser] Teacher $actor): JsonResponse
    {
        if (!$this->isGranted(OrganizationContext::ROLE_CROSS_ORGANIZATION)) {
            return $this->json(['error' => 'Доступно только суперадминистратору.'], 403);
        }

        try {
            return $this->json($this->userRolesService->update($id, UserRolesDto::fromJson($request->getContent()), $actor));
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        } catch (HttpExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (UniqueConstraintViolationException|ForeignKeyConstraintViolationException) {
            // Something named in the request was changed or deleted meanwhile.
            return $this->json(['error' => 'Данные только что изменились. Повторите попытку.'], 409);
        }
    }
}
