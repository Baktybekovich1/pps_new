<?php

namespace App\Repository;

use App\Entity\BilimtrackLinkRequest;
use App\Entity\Teacher;
use App\Service\Bilimtrack\BilimtrackProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BilimtrackLinkRequest>
 */
class BilimtrackLinkRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BilimtrackLinkRequest::class);
    }

    /**
     * One request per person, however many times they try. A single statement,
     * so that two attempts at once do not collide.
     */
    public function submit(BilimtrackProfile $profile): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO bilimtrack_link_request (bilimtrack_user_id, full_name, email, profile, created_at)
             VALUES (:id, :name, :email, :profile, :now)
             ON CONFLICT (bilimtrack_user_id) DO UPDATE
             SET full_name = EXCLUDED.full_name, email = EXCLUDED.email, profile = EXCLUDED.profile',
            [
                'id' => $profile->userId,
                'name' => $profile->fullName(),
                'email' => '' === $profile->email ? null : $profile->email,
                'profile' => $profile->toArray(),
                'now' => new \DateTimeImmutable(),
            ],
            ['profile' => Types::JSON, 'now' => Types::DATETIME_IMMUTABLE]
        );
    }

    /**
     * Without people who have got an account in another way since.
     *
     * @return BilimtrackLinkRequest[]
     */
    public function findPending(): array
    {
        return $this->createQueryBuilder('request')
            ->where('NOT EXISTS (
                SELECT teacher.id FROM '.Teacher::class.' teacher
                WHERE teacher.bilimtrackUserId = request.bilimtrackUserId
            )')
            ->orderBy('request.createdAt')
            ->addOrderBy('request.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param int[] $bilimtrackUserIds
     */
    public function removeFor(array $bilimtrackUserIds): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM bilimtrack_link_request WHERE bilimtrack_user_id IN (:ids)',
            ['ids' => $bilimtrackUserIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
    }
}
