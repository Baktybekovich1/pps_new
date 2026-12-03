<?php

namespace App\Service\Award;

use App\Dto\Award\GetAwardDto;
use App\Factory\Award\GetAwardDtoFactory;
use App\Tenant\OrganizationContext;
use Symfony\Bundle\SecurityBundle\Security;

readonly class AwardService
{
    public function __construct(
        private GetAwardDtoFactory  $getAwardDtoFactory,
        private OrganizationContext $organizationContext,
        private Security            $security,
    )
    {
    }

    public function getAll(): GetAwardDto
    {
        // The questionnaire is what a teacher fills in for their workplace.
        if (null !== $this->security->getUser() && !$this->organizationContext->isWorkplace()) {
            $award = new GetAwardDto();
            $award->isWorkplace = false;

            return $award;
        }

        return $this->getAwardDtoFactory->factory();
    }
}