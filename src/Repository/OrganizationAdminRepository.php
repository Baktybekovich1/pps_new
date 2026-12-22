<?php

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Teacher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganizationAdmin>
 */
class OrganizationAdminRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganizationAdmin::class);
    }

    public function isAdmin(Teacher $teacher, Organization $organization): bool
    {
        return null !== $this->findOneBy(['teacher' => $teacher, 'organization' => $organization]);
    }
}
