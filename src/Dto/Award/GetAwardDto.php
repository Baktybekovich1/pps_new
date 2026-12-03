<?php

namespace App\Dto\Award;

use Symfony\Component\Validator\Constraints as Assert;
class GetAwardDto
{
    /**
     * @var GetStageDto[]
     */
    #[Assert\Valid]
    public array $stages = [];

    /** False when the caller does not work at the organization they act for. */
    public bool $isWorkplace = true;

}