<?php

namespace App\Service\Bilimtrack;

/**
 * Who Bilimtrack says the person is. All ids are Bilimtrack's own.
 */
final readonly class BilimtrackProfile
{
    /**
     * @param array<int, array{organizationId: int, academicUnitId: int|null}> $workplaces
     */
    public function __construct(
        public int    $userId,
        public string $email,
        public string $lastName,
        public string $firstName,
        public string $middleName,
        public bool   $isTeacher,
        public array  $workplaces,
    )
    {
    }

    /**
     * @param array<mixed> $data
     *
     * @throws \InvalidArgumentException when it is not a profile
     */
    public static function fromArray(array $data): self
    {
        $userId = $data['userId'] ?? null;
        $isTeacher = $data['isTeacher'] ?? null;
        $workplaces = $data['workplaces'] ?? [];
        if (!is_int($userId) || $userId < 1 || !is_bool($isTeacher) || !is_array($workplaces)) {
            throw new \InvalidArgumentException('Not a Bilimtrack profile.');
        }

        $known = [];
        foreach ($workplaces as $workplace) {
            $organizationId = $workplace['organizationId'] ?? null;
            $academicUnitId = $workplace['academicUnitId'] ?? null;
            if (!is_int($organizationId) || (null !== $academicUnitId && !is_int($academicUnitId))) {
                throw new \InvalidArgumentException('Not a Bilimtrack workplace.');
            }
            $known[] = ['organizationId' => $organizationId, 'academicUnitId' => $academicUnitId];
        }

        return new self(
            $userId,
            self::text($data['email'] ?? null),
            self::text($data['lastName'] ?? null),
            self::text($data['firstName'] ?? null),
            self::text($data['middleName'] ?? null),
            $isTeacher,
            $known,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public function fullName(): string
    {
        return implode(' ', array_filter(
            [$this->lastName, $this->firstName, $this->middleName],
            static fn (string $part) => '' !== $part
        ));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
