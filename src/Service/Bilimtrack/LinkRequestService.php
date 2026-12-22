<?php

namespace App\Service\Bilimtrack;

use App\Entity\BilimtrackLinkRequest;
use App\Exception\BilimtrackUnavailable;
use App\Repository\BilimtrackLinkRequestRepository;
use App\Repository\TeacherRepository;
use App\Service\Admin\UserRolesService;
use App\Tenant\OrganizationFilterConfigurator;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A super admin's decision on who a person from Bilimtrack is. Linking hands
 * over the account with all its awards, so everything is checked again at the
 * moment of the decision. The exceptions carry messages for the user.
 */
class LinkRequestService
{
    public function __construct(
        private readonly EntityManagerInterface          $entityManager,
        private readonly BilimtrackLinkRequestRepository $linkRequestRepository,
        private readonly TeacherRepository               $teacherRepository,
        private readonly BilimtrackLoginService          $loginService,
        private readonly UserRolesService                $userRolesService,
        private readonly OrganizationFilterConfigurator  $isolation,
    )
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        return $this->isolation->withoutIsolation(function () {
            $requests = $this->linkRequestRepository->findPending();
            $accounts = [] === $requests ? [] : $this->teacherRepository->findUnlinkedIdentities();

            $candidates = [];
            foreach ($requests as $i => $request) {
                $candidates[$i] = $this->loginService->similarAccounts($this->profile($request), $accounts);
            }
            $candidateIds = array_column(array_merge(...$candidates), 'id');
            $answers = $this->teacherRepository->countAnswers($candidateIds);
            $rights = $this->userRolesService->rights($candidateIds);

            return array_map(static fn (BilimtrackLinkRequest $request, array $similar) => [
                'id' => $request->getId(),
                'fullName' => $request->getFullName(),
                'email' => $request->getEmail(),
                'createdAt' => $request->getCreatedAt()->format(\DATE_ATOM),
                'candidates' => array_map(static fn (array $account) => [
                    'teacherId' => $account['id'],
                    'fullName' => TeacherRepository::fullName($account),
                    'email' => $account['email'],
                    'answers' => $answers[$account['id']] ?? 0,
                    // Linking hands these over as well.
                    'rights' => $rights[$account['id']] ?? [],
                ], $similar),
            ], $requests, $candidates);
        });
    }

    /**
     * @param int|null $teacherId the account that is theirs, null to create a new one
     */
    public function resolve(int $requestId, ?int $teacherId): void
    {
        try {
            // Not wrapInTransaction(): it would flush at the end, and a
            // collision inside createTeacher() closes the entity manager.
            $resolved = $this->isolation->withoutIsolation(
                fn () => $this->entityManager->getConnection()->transactional(fn () => $this->decide($requestId, $teacherId))
            );
        } catch (UniqueConstraintViolationException) {
            $resolved = false;
        } catch (BilimtrackUnavailable) {
            throw new ConflictHttpException('Не удалось создать аккаунт: почта только что занята. Повторите попытку.');
        }

        if (!$resolved) {
            throw new ConflictHttpException('Этот человек уже связан с аккаунтом рейтинга.');
        }
    }

    /**
     * @return bool false when the person has got an account in another way; the
     *              request is pointless then and is removed
     */
    private function decide(int $requestId, ?int $teacherId): bool
    {
        // A resolved request is deleted, so whoever waited for the lock finds nothing.
        $request = $this->linkRequestRepository->find($requestId, LockMode::PESSIMISTIC_WRITE)
            ?? throw new ConflictHttpException('Заявка уже обработана.');
        $userId = $request->getBilimtrackUserId();

        $done = null === $this->teacherRepository->findOneBy(['bilimtrackUserId' => $userId]);
        if ($done && null !== $teacherId) {
            $this->link($request, $teacherId);
        } elseif ($done) {
            $this->loginService->createTeacher($this->profile($request));
            // Closed: someone else has created the account first.
            $done = $this->entityManager->isOpen();
        }
        $this->linkRequestRepository->removeFor([$userId]);

        return $done;
    }

    private function link(BilimtrackLinkRequest $request, int $teacherId): void
    {
        $connection = $this->entityManager->getConnection();
        $teacher = $connection->fetchAssociative('SELECT bilimtrack_user_id FROM teacher WHERE id = ? FOR UPDATE', [$teacherId]);
        if (false !== $teacher && null !== $teacher['bilimtrack_user_id']) {
            throw new ConflictHttpException('Этот аккаунт уже связан с другим человеком.');
        }

        $candidates = $this->loginService->similarAccounts($this->profile($request), $this->teacherRepository->findUnlinkedIdentities());
        if (!in_array($teacherId, array_column($candidates, 'id'), true)) {
            throw new UnprocessableEntityHttpException('Этот аккаунт не похож на человека из заявки.');
        }

        // The names and workplaces are taken from Bilimtrack at the next login.
        $connection->executeStatement(
            'UPDATE teacher SET bilimtrack_user_id = ? WHERE id = ?',
            [$request->getBilimtrackUserId(), $teacherId]
        );
    }

    private function profile(BilimtrackLinkRequest $request): BilimtrackProfile
    {
        return BilimtrackProfile::fromArray($request->getProfile());
    }
}
