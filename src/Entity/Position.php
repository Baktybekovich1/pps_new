<?php

namespace App\Entity;

use App\Repository\PositionRepository;
use App\Tenant\OrganizationOwnedInterface;
use App\Tenant\OrganizationOwnedTrait;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity(repositoryClass: PositionRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_POSITION_ORG_NAME', columns: ['organization_id', 'name'])]
#[UniqueEntity(fields: ['organization', 'name'], message: 'Такая должность уже есть')]
class Position implements OrganizationOwnedInterface
{
    use OrganizationOwnedTrait;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['position:read','teacher:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Groups(['position:read','teacher:read'])]
    private string $name;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['position:read','teacher:read'])]
    private ?string $reduction = null;

    public function __toString(): string
    {
        return $this->getName();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getReduction(): ?string
    {
        return $this->reduction;
    }

    public function setReduction(?string $r): self
    {
        $this->reduction = $r;
        return $this;
    }
}
