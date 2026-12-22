<?php

namespace App\Tests\Tenant;

use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Position;
use App\Entity\QuestionSubtitle;
use App\Entity\QuestionTitle;
use App\Entity\Stage;
use App\Entity\Teacher;
use App\Entity\TeacherAnswer;
use App\Entity\TeacherOrganization;
use App\Entity\Years;
use App\Tenant\OrganizationContext;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Positions belong to an organization and are held per workplace; the type of an
 * organization decides what its units are called.
 */
class PositionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    private Organization $university;
    private Organization $college;
    private Institute $institute;
    private Institute $department;
    private Position $docent;
    private Position $lecturer;
    private Position $collegeLecturer;
    private Teacher $both;
    private Teacher $colleague;
    private Teacher $admin;
    private Teacher $superAdmin;
    private Years $year;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE director, teacher_answer, results_of_year, years, teacher_organization, question_subtitle,
             question_title, stage, institute, position, teacher, organization RESTART IDENTITY CASCADE'
        );

        $this->university = $this->save((new Organization())->setName('University')->setType(Organization::TYPE_UNIVERSITY));
        $this->college = $this->save((new Organization())->setName('College'));
        $this->institute = $this->save((new Institute())->setName('IT')->setOrganization($this->university));
        $this->department = $this->save((new Institute())->setName('Design')->setOrganization($this->college));

        $this->docent = $this->position('Docent', $this->university);
        $this->lecturer = $this->position('Lecturer', $this->university);
        $this->collegeLecturer = $this->position('Lecturer', $this->college);

        $this->both = $this->teacher('both@example.test', 'Both', ['ROLE_TEACHER']);
        $this->workplace($this->both, $this->institute, $this->docent);
        $this->workplace($this->both, $this->department, $this->collegeLecturer);
        $this->colleague = $this->teacher('colleague@example.test', 'Colleague', ['ROLE_TEACHER']);
        $this->workplace($this->colleague, $this->institute, $this->docent);
        $this->admin = $this->teacher('admin@example.test', 'Admin', ['ROLE_TEACHER']);
        $this->save(new OrganizationAdmin($this->admin, $this->university));
        $this->workplace($this->admin, $this->institute, $this->lecturer);
        $this->superAdmin = $this->teacher('super@example.test', 'Super', ['ROLE_TEACHER', OrganizationContext::ROLE_CROSS_ORGANIZATION]);

        $this->year = (new Years())->setName('2026')->setIsCurrent(true)->setIsLocked(false);
        $this->year->setOrganization($this->university);
        $this->save($this->year);

        $stage = (new Stage())->setName('Stage')->setActive(true);
        $stage->setOrganization($this->university);
        $this->save($stage);
        $title = (new QuestionTitle())->setName('Title')->setStage($stage);
        $title->setOrganization($this->university);
        $this->save($title);
        $question = (new QuestionSubtitle())->setName('Question')->setTitle($title)->setPoint(10);
        $question->setOrganization($this->university);
        $this->save($question);

        $answer = (new TeacherAnswer())->setTeacher($this->colleague)->setSubtitle($question)->setLink('x')->setActive(true)->setAcademicYear($this->year);
        $answer->setOrganization($this->university);
        $this->save($answer);

        $this->em->flush();
        $this->em->clear();
    }

    public function testEachOrganizationListsOnlyItsOwnPositions(): void
    {
        self::assertSame(['Docent', 'Lecturer'], array_column($this->json('GET', '/api/organizations/'.$this->university->getId().'/positions'), 'name'));
        self::assertSame(['Lecturer'], array_column($this->json('GET', '/api/organizations/'.$this->college->getId().'/positions', $this->admin), 'name'));
    }

    public function testRatingRanksOnlyHoldersOfThePositionInThatOrganization(): void
    {
        $rating = $this->json('GET', sprintf('/api/rating/organization/%d/positions/%d/teachers', $this->university->getId(), $this->docent->getId()));

        self::assertSame('Docent', $rating['position']['name']);
        self::assertSame(['Colleague Person', 'Both Person'], array_map(static fn ($r) => trim($r['fullName']), $rating['teachers']));
        self::assertSame([10, 0], array_column($rating['teachers'], 'points'));
        self::assertSame(['IT', 'IT'], array_column($rating['teachers'], 'institute'));
    }

    public function testRatingsCountTeachersWhoAreNotOnTheStaff(): void
    {
        // setUp clears the entity manager, so the fixtures are fetched again.
        $fresh = fn (object $entity) => $this->em->find($entity::class, $entity->getId());
        [$this->institute, $this->department, $this->docent, $this->collegeLecturer, $this->year, $this->university, $this->college]
            = array_map($fresh, [$this->institute, $this->department, $this->docent, $this->collegeLecturer, $this->year, $this->university, $this->college]);
        $freelancer = $this->teacher('freelancer@example.test', 'Freelancer', ['ROLE_TEACHER']);
        foreach ([[$this->institute, $this->docent], [$this->department, $this->collegeLecturer]] as [$institute, $position]) {
            $this->save((new TeacherOrganization())->setTeacher($freelancer)->setOrganization($institute->getOrganization())
                ->setInstitute($institute)->setRegular(false)->setPosition($position));
        }
        $question = $this->em->getRepository(QuestionSubtitle::class)->findOneBy([]);
        $answer = (new TeacherAnswer())->setTeacher($freelancer)->setSubtitle($question)->setLink('y')->setActive(true)->setAcademicYear($this->year);
        $answer->setOrganization($question->getOrganization());
        $this->save($answer);
        $this->em->flush();
        $ids = [$this->university->getId(), $this->college->getId(), $this->institute->getId(), $this->department->getId(), $question->getTitle()->getId(), $question->getId()];
        $this->em->clear();
        [$university, $college, $institute, $department, $title, $subtitle] = $ids;

        $points = fn (string $path, ?Teacher $as = null) => array_column($this->json('GET', $path, $as)['institutes'], 'points', 'name');
        self::assertEquals(20, $points("/api/rating/organization/$university/institutes")['IT']);
        // Points earned at one organization do not follow the teacher to another.
        self::assertEquals(0, $points("/api/rating/organization/$college/institutes")['Design']);
        // The list across organizations, which only a super admin sees.
        $all = $points('/api/rating/institutes', $this->em->getRepository(Teacher::class)->findOneBy(['email' => 'super@example.test']));
        self::assertEquals([20, 0], [$all['IT'], $all['Design']]);

        $listed = function (string $path): array {
            $rows = $this->json('GET', $path)['teachers'];
            return array_combine(array_map(static fn ($r) => trim($r['fullName'] ?? $r['name']), $rows), array_map(static fn ($r) => (int) ($r['points'] ?? $r['point']), $rows));
        };
        self::assertSame(10, $listed("/api/rating/organization/$university/institutes/$institute/teachers")['Freelancer Person'] ?? null);
        self::assertSame(0, $listed("/api/rating/organization/$college/institutes/$department/teachers")['Freelancer Person'] ?? null);
        self::assertArrayHasKey('Person Freelancer', $listed("/api/rating/organization/$university/awards/$title/$subtitle/teachers"));
    }

    public function testRatingRefusesAPositionOfAnotherOrganization(): void
    {
        $this->request('GET', sprintf('/api/rating/organization/%d/positions/%d/teachers', $this->college->getId(), $this->docent->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testProfileKeepsADifferentPositionPerWorkplace(): void
    {
        $profile = $this->json('GET', '/api/teacher/name', $this->both)[0];

        $names = array_column($profile['institutes'], 'positionName', 'organizationName');
        self::assertSame(['University' => 'Docent', 'College' => 'Lecturer'], $names);
        $types = array_column($profile['institutes'], 'organizationType', 'organizationName');
        self::assertSame(['University' => 'university', 'College' => 'college'], $types);
    }

    public function testSavingTheProfileChangesThePositionOfOneWorkplace(): void
    {
        $this->request('PUT', '/api/me/registration-step2', $this->both, $this->step2([
            [$this->institute, $this->lecturer->getId()],
            [$this->department, $this->collegeLecturer->getId()],
        ]));
        self::assertResponseIsSuccessful();

        self::assertSame($this->lecturer->getId(), $this->positionIdOf($this->both, $this->university));
        self::assertSame($this->collegeLecturer->getId(), $this->positionIdOf($this->both, $this->college));
    }

    public function testPositionOfAnotherOrganizationIsRefused(): void
    {
        $this->request('PUT', '/api/me/registration-step2', $this->both, $this->step2([[$this->department, $this->docent->getId()]]));

        self::assertResponseStatusCodeSame(422);
    }

    public function testPositionIsRequiredWhereTheOrganizationHasPositions(): void
    {
        $this->request('PUT', '/api/me/registration-step2', $this->both, $this->step2([[$this->department, null]]));

        self::assertResponseStatusCodeSame(422);
    }

    public function testAdminManagesOnlyTheirOrganizationsPositions(): void
    {
        self::assertSame(['Docent', 'Lecturer'], array_column($this->json('GET', '/api/admin/positions', $this->admin), 'name'));

        $this->request('POST', '/api/admin/positions', $this->admin, ['name' => 'Professor']);
        self::assertResponseStatusCodeSame(201);
        $created = $this->em->getRepository(Position::class)->findOneBy(['name' => 'Professor']);
        self::assertSame($this->university->getId(), $created?->getOrganization()?->getId());

        $this->request('PUT', '/api/admin/positions/'.$this->collegeLecturer->getId(), $this->admin, ['name' => 'Hijacked']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSameNameMayExistInTwoOrganizationsButNotTwiceInOne(): void
    {
        $this->request('POST', '/api/admin/positions', $this->superAdmin, ['name' => 'Docent'], $this->college);
        self::assertResponseStatusCodeSame(201);

        $this->request('POST', '/api/admin/positions', $this->superAdmin, ['name' => 'Docent'], $this->college);
        self::assertResponseStatusCodeSame(409);
    }

    public function testOrganizationTypeIsPublishedAndEditable(): void
    {
        self::assertSame('university', $this->json('GET', '/api/organizations/'.$this->university->getId())['type']);
        self::assertSame(['college', 'university'], array_column($this->json('GET', '/api/organizations'), 'type'));

        $this->client->request('POST', '/api/admin/organizations/'.$this->university->getId(), ['type' => 'college'], [], $this->headers($this->admin));
        self::assertResponseIsSuccessful();
        self::assertSame('college', $this->json('GET', '/api/organizations/'.$this->university->getId())['type']);

        $this->client->request('POST', '/api/admin/organizations/'.$this->university->getId(), ['type' => 'school'], [], $this->headers($this->admin));
        self::assertResponseStatusCodeSame(400);
    }

    public function testRoleTellsTheTypeOfTheActingOrganization(): void
    {
        self::assertSame('university', $this->json('GET', '/api/get/role', $this->admin)['organization']['type']);
    }

    private function save(object $entity): object
    {
        $this->em->persist($entity);
        $this->em->flush();

        return $entity;
    }

    private function position(string $name, Organization $organization): Position
    {
        $position = (new Position())->setName($name);
        $position->setOrganization($organization);

        return $this->save($position);
    }

    private function teacher(string $email, string $firstName, array $roles): Teacher
    {
        return $this->save((new Teacher())->setEmail($email)->setFirstName($firstName)->setLastName('Person')->setMiddleName('')->setRoles($roles));
    }

    private function workplace(Teacher $teacher, Institute $institute, Position $position): void
    {
        $this->save((new TeacherOrganization())
            ->setTeacher($teacher)
            ->setOrganization($institute->getOrganization())
            ->setInstitute($institute)
            ->setRegular(true)
            ->setPosition($position));
    }

    private function positionIdOf(Teacher $teacher, Organization $organization): ?int
    {
        $id = $this->em->getConnection()->fetchOne(
            'SELECT position_id FROM teacher_organization WHERE teacher_id = ? AND organization_id = ?',
            [$teacher->getId(), $organization->getId()]
        );

        return null === $id ? null : (int) $id;
    }

    /**
     * @param array<array{0: Institute, 1: ?int}> $workplaces
     */
    private function step2(array $workplaces): array
    {
        return [
            'firstName' => 'Both',
            'lastName' => 'Person',
            'workplaces' => array_map(static fn (array $w) => [
                'organizationId' => $w[0]->getOrganization()->getId(),
                'instituteId' => $w[0]->getId(),
                'regular' => true,
                'positionId' => $w[1],
            ], $workplaces),
        ];
    }

    private function headers(?Teacher $as, ?Organization $actingFor = null): array
    {
        $headers = [];
        if (null !== $as) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.static::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        }
        if (null !== $actingFor) {
            $headers['HTTP_X_ORGANIZATION_ID'] = (string) $actingFor->getId();
        }

        return $headers;
    }

    private function request(string $method, string $path, ?Teacher $as = null, ?array $body = null, ?Organization $actingFor = null): void
    {
        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json'] + $this->headers($as, $actingFor), null === $body ? null : json_encode($body));
    }

    private function json(string $method, string $path, ?Teacher $as = null): array
    {
        $this->request($method, $path, $as);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }
}
