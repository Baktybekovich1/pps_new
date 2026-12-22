<?php

namespace App\Tenant;

use Doctrine\DBAL\LockMode;

/**
 * Makes find() obey OrganizationFilter, for repositories of
 * {@see OrganizationOwnedInterface} entities.
 *
 * Doctrine answers find() from memory when the entity is already loaded, and
 * then no query runs for the filter to constrain. The caller's own expert
 * record, for one, is loaded with their account before the filter is on.
 */
trait OrganizationOwnedRepositoryTrait
{
    public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?object
    {
        $entity = $this->findOneBy(['id' => $id]);

        return null === $entity || null === $lockMode ? $entity : parent::find($id, $lockMode, $lockVersion);
    }
}
