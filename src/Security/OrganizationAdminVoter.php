<?php

namespace App\Security;

use App\Entity\Teacher;
use App\Repository\OrganizationAdminRepository;
use App\Tenant\OrganizationContext;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Answers ROLE_ADMIN for the organization the request is about.
 *
 * The role is never stored on the account: the affirmative strategy would let
 * a stored one through for every organization. Super admins do not need a row,
 * role_hierarchy gives them ROLE_ADMIN.
 *
 * @extends Voter<string, mixed>
 */
class OrganizationAdminVoter extends Voter
{
    public const ROLE_ADMIN = 'ROLE_ADMIN';

    public function __construct(
        private readonly OrganizationContext         $context,
        private readonly OrganizationAdminRepository $organizationAdminRepository,
    )
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ROLE_ADMIN === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof Teacher) {
            return false;
        }

        $organization = $this->context->get();

        return null !== $organization && $this->organizationAdminRepository->isAdmin($user, $organization);
    }
}
