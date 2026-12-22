<?php

namespace App\Dto\Admin;

/**
 * Every role a person is to have, as sent by the "Пользователи" page. Built by
 * hand rather than with MapRequestPayload: a missing key must be refused, not
 * taken for "remove the role".
 */
final readonly class UserRolesDto
{
    private const MAX_ID = 2147483647;
    private const MAX_JOB_TITLE = 255;

    /**
     * @param int[]                                                  $adminOrganizationIds
     * @param int[]                                                  $directorInstituteIds
     * @param array{organizationId: int|null, jobTitle: string}|null $expert an old expert may have no organization
     */
    private function __construct(
        public bool   $isSuperAdmin,
        public array  $adminOrganizationIds,
        public array  $directorInstituteIds,
        public ?array $expert,
    )
    {
    }

    /**
     * @throws \InvalidArgumentException with a message for the user
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_bool($data['isSuperAdmin'] ?? null) || !array_key_exists('expert', $data)) {
            throw new \InvalidArgumentException('Переданы не все роли.');
        }

        return new self(
            $data['isSuperAdmin'],
            self::ids($data['adminOrganizationIds'] ?? null),
            self::ids($data['directorInstituteIds'] ?? null),
            null === $data['expert'] ? null : self::expert($data['expert']),
        );
    }

    /**
     * @phpstan-assert-if-true int $value
     */
    public static function isId(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_ID;
    }

    /**
     * @return int[]
     */
    private static function ids(mixed $ids): array
    {
        if (!is_array($ids) || $ids !== array_filter($ids, self::isId(...))) {
            throw new \InvalidArgumentException('Неверный список организаций или подразделений.');
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array{organizationId: int|null, jobTitle: string}
     */
    private static function expert(mixed $expert): array
    {
        $organizationId = $expert['organizationId'] ?? null;
        $jobTitle = is_array($expert) && is_string($expert['jobTitle'] ?? null) ? trim($expert['jobTitle']) : '';
        if ('' === $jobTitle || mb_strlen($jobTitle) > self::MAX_JOB_TITLE) {
            throw new \InvalidArgumentException('Укажите название роли эксперта, не длиннее 255 знаков.');
        }
        if (null !== $organizationId && !self::isId($organizationId)) {
            throw new \InvalidArgumentException('Неверная организация эксперта.');
        }

        return ['organizationId' => $organizationId, 'jobTitle' => $jobTitle];
    }
}
