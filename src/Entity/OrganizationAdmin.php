<?php

namespace App\Entity;

use App\Repository\OrganizationAdminRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Makes an account the admin of one organization.
 *
 * Separate from teacher_organization: administering an organization does not
 * require working there. Deliberately not OrganizationOwnedInterface, since
 * OrganizationContext reads these rows to find out which organizations the
 * account may act for, before any of them is chosen.
 */
#[ORM\Entity(repositoryClass: OrganizationAdminRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_ORGANIZATION_ADMIN', columns: ['teacher_id', 'organization_id'])]
class OrganizationAdmin
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $teacher;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Organization $organization;

    public function __construct(Teacher $teacher, Organization $organization)
    {
        $this->teacher = $teacher;
        $this->organization = $organization;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTeacher(): Teacher
    {
        return $this->teacher;
    }

    public function getOrganization(): Organization
    {
        return $this->organization;
    }
}
