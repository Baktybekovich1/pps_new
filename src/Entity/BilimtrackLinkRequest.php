<?php

namespace App\Entity;

use App\Repository\BilimtrackLinkRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Someone from Bilimtrack who looks like an existing account that is not
 * linked yet. A super admin decides whether it is the same person.
 *
 * Written only by BilimtrackLinkRequestRepository::submit().
 */
#[ORM\Entity(repositoryClass: BilimtrackLinkRequestRepository::class, readOnly: true)]
class BilimtrackLinkRequest
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(unique: true)]
    private int $bilimtrackUserId;

    #[ORM\Column(type: Types::TEXT)]
    private string $fullName;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    /** @var array<string, mixed> what BilimtrackProfile::fromArray() takes */
    #[ORM\Column(type: Types::JSON)]
    private array $profile = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBilimtrackUserId(): int
    {
        return $this->bilimtrackUserId;
    }

    public function getFullName(): string
    {
        return $this->fullName;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    /**
     * @return array<string, mixed>
     */
    public function getProfile(): array
    {
        return $this->profile;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
