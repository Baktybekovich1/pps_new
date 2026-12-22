<?php

namespace App\Tests\Bilimtrack;

use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Three organizations known to Bilimtrack, one that is not, and an institute
 * of МУИТ mapped to the Bilimtrack unit 82.
 */
abstract class BilimtrackTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;
    protected Connection $db;

    protected Organization $comtehno;
    protected Organization $muit;
    protected Organization $unmapped;
    protected Institute $comtehnoUnit;
    protected Institute $muitUnit;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // The fake Bilimtrack lives in the container, so it has to survive
        // several requests of one test.
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->db->executeStatement(
            'TRUNCATE bilimtrack_link_request, director, teacher_answer, results_of_year, years, teacher_organization,
             question_subtitle, question_title, stage, institute, position, teacher, organization RESTART IDENTITY CASCADE'
        );

        $this->comtehno = $this->organization('Комтехно', 18);
        $this->muit = $this->organization('МУИТ', 19);
        $this->unmapped = $this->organization('Другая', null);
        $this->comtehnoUnit = $this->institute('Отделение', $this->comtehno, 41);
        $this->muitUnit = $this->institute('Институт', $this->muit, 82);
        $this->em->flush();
    }

    protected function organization(string $name, ?int $bilimtrackId): Organization
    {
        $organization = (new Organization())->setName($name)->setBilimtrackId($bilimtrackId);
        $this->em->persist($organization);

        return $organization;
    }

    protected function institute(string $name, Organization $organization, ?int $unitId): Institute
    {
        $institute = (new Institute())->setName($name)->setOrganization($organization)->setBilimtrackUnitId($unitId);
        $this->em->persist($institute);

        return $institute;
    }

    protected function teacher(string $email, string $lastName, string $firstName, ?int $bilimtrackId = null): Teacher
    {
        $teacher = (new Teacher())
            ->setEmail($email)
            ->setLastName($lastName)
            ->setFirstName($firstName)
            ->setMiddleName('Прежнее')
            ->setBilimtrackUserId($bilimtrackId);
        $this->em->persist($teacher);
        $this->em->flush();

        return $teacher;
    }

    protected function workplace(Teacher $teacher, Institute $institute): void
    {
        $this->em->persist((new TeacherOrganization())
            ->setTeacher($teacher)
            ->setOrganization($institute->getOrganization())
            ->setInstitute($institute)
            ->setRegular(true));
        $this->em->flush();
    }

    protected function rows(string $table): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM '.$table);
    }

    protected function column(Teacher $teacher, string $column): mixed
    {
        return $this->db->fetchOne(sprintf('SELECT %s FROM teacher WHERE id = ?', $column), [$teacher->getId()]);
    }

    protected function pendingRequest(int $bilimtrackId): void
    {
        $this->db->executeStatement(
            "INSERT INTO bilimtrack_link_request (bilimtrack_user_id, full_name, email, profile, created_at)
             VALUES (?, 'Кто-то', NULL, '{}', now())",
            [$bilimtrackId]
        );
    }
}
