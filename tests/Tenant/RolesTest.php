<?php

namespace App\Tests\Tenant;

use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use App\Tenant\OrganizationContext;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261222010000;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin rights are held per organization, and giving or taking one role leaves
 * a person's other roles alone.
 */
class RolesTest extends WebTestCase
{
    private const SUPER = OrganizationContext::ROLE_CROSS_ORGANIZATION;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    private Organization $orgA;
    private Organization $orgB;
    private Institute $instituteA;
    private Institute $instituteB;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE director, expert, teacher_organization, institute, position, teacher, organization RESTART IDENTITY CASCADE'
        );

        $this->orgA = $this->save((new Organization())->setName('Alpha'));
        $this->orgB = $this->save((new Organization())->setName('Beta'));
        $this->instituteA = $this->save((new Institute())->setName('Institute A')->setOrganization($this->orgA));
        $this->instituteB = $this->save((new Institute())->setName('Institute B')->setOrganization($this->orgB));
    }

    protected function tearDown(): void
    {
        // API Platform remaps the JSON media type in this static when it renders
        // an error; a real request starts in a fresh process, tests share one.
        (new \ReflectionProperty(Request::class, 'formats'))->setValue(null, null);

        parent::tearDown();
    }

    public function testAdminOfOneOrganizationIsNotAdminOfAnother(): void
    {
        $admin = $this->teacher('ab@example.test', ['ROLE_TEACHER'], [$this->instituteA, $this->instituteB]);
        $this->makeAdmin($admin, $this->orgA);
        $directorB = $this->director($this->teacher('director@example.test', ['ROLE_DIRECTOR'], [$this->instituteB]), $this->instituteB);

        foreach (['/api/admin/positions', '/api/admin/experts', '/api/teacher/', '/api/director/'] as $path) {
            $this->request('GET', $path, $admin, $this->orgA);
            self::assertResponseStatusCodeSame(200, $path);

            $this->request('GET', $path, $admin, $this->orgB);
            self::assertResponseStatusCodeSame(403, $path);

            // Two organizations and none chosen: there is nothing to administer.
            $this->request('GET', $path, $admin);
            self::assertResponseStatusCodeSame(403, $path);
        }

        $this->request('DELETE', '/api/directors/'.$directorB, $admin, $this->orgB);
        self::assertResponseStatusCodeSame(403);
        $this->request('POST', '/api/directors', $admin, $this->orgB, ['institute' => '/api/institutes/'.$this->instituteB->getId()]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminKeepsAccessWithoutAWorkplaceThere(): void
    {
        $admin = $this->teacher('outsider@example.test', ['ROLE_TEACHER'], [$this->instituteB]);
        $this->makeAdmin($admin, $this->orgA);

        $this->request('GET', '/api/admin/positions', $admin, $this->orgA);
        self::assertResponseIsSuccessful();
        $this->request('GET', '/api/admin/positions', $admin, $this->orgB);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminRightsOfSomeoneElseGiveNothing(): void
    {
        $this->makeAdmin($this->teacher('admin@example.test', ['ROLE_TEACHER'], [$this->instituteA]), $this->orgA);
        $colleague = $this->teacher('colleague@example.test', ['ROLE_TEACHER'], [$this->instituteA]);

        $this->request('GET', '/api/admin/positions', $colleague, $this->orgA);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminAdministersEverything(): void
    {
        $super = $this->teacher('super@example.test', [self::SUPER], [$this->instituteA]);

        foreach ([$this->orgA, $this->orgB, null] as $actingFor) {
            $this->request('GET', '/api/admin/positions', $super, $actingFor);
            self::assertResponseIsSuccessful();
        }
        self::assertSame('admin', $this->roleOf($super)['role']);
    }

    public function testAssigningDirectorKeepsSuperAdmin(): void
    {
        $before = ['ROLE_TEACHER', 'ROLE_EXPERT', self::SUPER];
        $super = $this->teacher('super@example.test', $before, [$this->instituteA]);

        $this->appoint($super, $super, $this->instituteA);

        self::assertSame([...$before, 'ROLE_DIRECTOR'], $this->storedRoles($super));
    }

    public function testRemovingLastDirectorKeepsOtherRoles(): void
    {
        $super = $this->teacher('super@example.test', [self::SUPER], []);
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR', 'ROLE_TEACHER', 'ROLE_EXPERT'], [$this->instituteA, $this->instituteB]);
        $first = $this->director($director, $this->instituteA);
        $last = $this->director($director, $this->instituteB);

        $this->request('DELETE', '/api/admin/director/'.$first, $super);
        self::assertContains('ROLE_DIRECTOR', $this->storedRoles($director));

        $this->request('DELETE', '/api/admin/director/'.$last, $super);
        self::assertSame(['ROLE_TEACHER', 'ROLE_EXPERT'], $this->storedRoles($director));
    }

    public function testSomeoneLeftWithoutRolesIsATeacher(): void
    {
        $super = $this->teacher('super@example.test', [self::SUPER], []);
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR'], [$this->instituteA]);

        $this->request('DELETE', '/api/admin/director/'.$this->director($director, $this->instituteA), $super);

        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($director));
    }

    public function testExpertRoleComesAndGoesAlone(): void
    {
        $admin = $this->teacher('admin@example.test', ['ROLE_TEACHER'], [$this->instituteA]);
        $this->makeAdmin($admin, $this->orgA);
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR', self::SUPER], [$this->instituteA]);

        $this->request('POST', '/api/admin/experts', $admin, null, ['teacherId' => $director->getId(), 'jobTitle' => 'Expert']);
        self::assertResponseIsSuccessful();
        self::assertSame(['ROLE_DIRECTOR', self::SUPER, 'ROLE_EXPERT'], $this->storedRoles($director));

        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];
        $this->request('DELETE', '/api/admin/experts/'.$id, $admin);
        self::assertSame(['ROLE_DIRECTOR', self::SUPER], $this->storedRoles($director));
    }

    /**
     * API Platform fills nested objects from the request body, so a role sent
     * as part of an expert or a director used to be stored as is.
     */
    public function testRolesCannotBeWrittenThroughTheApi(): void
    {
        $super = $this->teacher('super@example.test', [self::SUPER], []);
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR'], [$this->instituteA]);
        $directorId = $this->director($director, $this->instituteA);
        $roles = ['ROLE_ADMIN', self::SUPER];

        $this->request('PATCH', '/api/directors/'.$directorId, $super, null, ['teacher' => ['firstName' => 'Renamed', 'roles' => $roles]]);
        $this->request('POST', '/api/experts', $super, $this->orgA, ['jobTitle' => 'x', 'teacher' => ['email' => 'new@example.test', 'roles' => $roles]]);

        // Both writes went through, only the roles were left out.
        $stored = $this->em->getConnection()->fetchAllKeyValue('SELECT email, roles FROM teacher WHERE id <> ?', [$super->getId()]);
        self::assertArrayHasKey('new@example.test', $stored);
        self::assertSame('Renamed', $this->em->getConnection()->fetchOne('SELECT first_name FROM teacher WHERE id = ?', [$director->getId()]));
        self::assertSame(['ROLE_TEACHER'], json_decode($stored['new@example.test'], true));
        self::assertContains('ROLE_DIRECTOR', json_decode($stored['director@example.test'], true));
        self::assertStringNotContainsString('ADMIN', implode($stored));
    }

    public function testRoleEndpointListsAllRoles(): void
    {
        $person = $this->teacher('both@example.test', ['ROLE_TEACHER', 'ROLE_DIRECTOR', 'ROLE_EXPERT'], [$this->instituteA, $this->instituteB]);
        $this->makeAdmin($person, $this->orgA);
        $this->director($person, $this->instituteA);
        $this->em->getConnection()->insert('expert', ['teacher_id' => $person->getId(), 'organization_id' => $this->orgA->getId(), 'job_title' => 'x']);

        $inA = $this->roleOf($person, $this->orgA);
        self::assertSame('admin', $inA['role']);
        self::assertSame(['admin', 'director', 'expert', 'teacher'], $inA['roles']);

        foreach ([$this->orgB, null] as $actingFor) {
            $elsewhere = $this->roleOf($person, $actingFor);
            self::assertSame('teacher', $elsewhere['role']);
            self::assertSame(['teacher'], $elsewhere['roles']);
        }
    }

    public function testRoleEndpointOffersTheOrganizationsOneAdministers(): void
    {
        $admin = $this->teacher('outsider@example.test', ['ROLE_TEACHER'], []);
        $this->makeAdmin($admin, $this->orgB);

        $answer = $this->roleOf($admin);

        self::assertSame('admin', $answer['role']);
        self::assertSame(['Beta'], array_column($answer['organizations'], 'name'));
        self::assertSame('Beta', $answer['organization']['name']);
    }

    public function testAssignCommandAddsAnOrganizationAndKeepsRoles(): void
    {
        $roles = ['ROLE_TEACHER', 'ROLE_DIRECTOR', self::SUPER];
        $person = $this->teacher('person@example.test', $roles, [$this->instituteA]);

        self::assertSame(1, $this->assign($person, ['organization' => (string) $this->orgB->getId()]), 'works only in Alpha');
        self::assertSame([], $this->administered($person));

        // Repeating the command is harmless.
        self::assertSame(0, $this->assign($person, ['organization' => (string) $this->orgA->getId()]));
        self::assertSame(0, $this->assign($person, ['organization' => (string) $this->orgA->getId()]));

        self::assertSame([$this->orgA->getId()], $this->administered($person));
        self::assertSame($roles, $this->storedRoles($person));
    }

    public function testAssignCommandGrantsSuperAdmin(): void
    {
        $person = $this->teacher('person@example.test', ['ROLE_DIRECTOR'], []);

        self::assertSame(0, $this->assign($person, ['--super' => true]));

        self::assertSame(['ROLE_DIRECTOR', self::SUPER], $this->storedRoles($person));
    }

    public function testMigrationGivesExistingAdminTheirOrganizations(): void
    {
        $people = [
            'admin' => $this->teacher('admin@example.test', [], [$this->instituteA, $this->instituteB]),
            'gaps' => $this->teacher('gaps@example.test', [], [$this->instituteB]),
            'super' => $this->teacher('super@example.test', [], [$this->instituteA]),
            'only' => $this->teacher('only@example.test', [], [$this->instituteA]),
            'teacher' => $this->teacher('teacher@example.test', [], [$this->instituteA]),
        ];
        $connection = $this->em->getConnection();

        // Schema changes are transactional in PostgreSQL, so the real migration
        // runs on the real table and everything is put back afterwards.
        $connection->beginTransaction();
        try {
            $this->migrate('down');
            $before = [
                'admin' => '["ROLE_TEACHER","ROLE_ADMIN","ROLE_DIRECTOR"]',
                // array_unique() used to leave gaps, which JSON stores as an object.
                'gaps' => '{"0":"ROLE_ADMIN","2":"ROLE_EXPERT"}',
                'super' => '["ROLE_ADMIN","ROLE_SUPER_ADMIN"]',
                'only' => '["ROLE_ADMIN"]',
                'teacher' => '["ROLE_TEACHER"]',
            ];
            foreach ($before as $who => $roles) {
                $connection->executeStatement('UPDATE teacher SET roles = ? WHERE id = ?', [$roles, $people[$who]->getId()]);
            }

            $this->migrate('up');

            self::assertSame([$this->orgA->getId(), $this->orgB->getId()], $this->administered($people['admin']));
            self::assertSame([$this->orgB->getId()], $this->administered($people['gaps']));
            self::assertSame([$this->orgA->getId()], $this->administered($people['only']));
            self::assertSame([], $this->administered($people['super']));
            self::assertSame([], $this->administered($people['teacher']));

            self::assertSame(['ROLE_TEACHER', 'ROLE_DIRECTOR'], $this->storedRoles($people['admin']));
            self::assertSame(['ROLE_EXPERT'], $this->storedRoles($people['gaps']));
            self::assertSame([self::SUPER], $this->storedRoles($people['super']));
            self::assertSame(['ROLE_TEACHER'], $this->storedRoles($people['only']));
            self::assertSame(['ROLE_TEACHER'], $this->storedRoles($people['teacher']));

            $this->migrate('down');

            self::assertSame(['ROLE_TEACHER', 'ROLE_DIRECTOR', 'ROLE_ADMIN'], $this->storedRoles($people['admin']));
            self::assertSame([self::SUPER, 'ROLE_ADMIN'], $this->storedRoles($people['super']));
            self::assertSame(['ROLE_TEACHER'], $this->storedRoles($people['teacher']));
        } finally {
            $connection->rollBack();
        }
    }

    private function migrate(string $direction): void
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261222010000.php';

        $connection = $this->em->getConnection();
        $migration = new Version20261222010000($connection, new NullLogger());
        $migration->{$direction}(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function appoint(Teacher $as, Teacher $teacher, Institute $institute): void
    {
        $this->request('POST', '/api/admin/director', $as, null, ['teacherId' => $teacher->getId(), 'instituteId' => $institute->getId()]);
        self::assertSame('true', $this->client->getResponse()->getContent());
    }

    private function director(Teacher $teacher, Institute $institute): int
    {
        $connection = $this->em->getConnection();
        $connection->insert('director', ['teacher_id' => $teacher->getId(), 'institute_id' => $institute->getId()]);

        return (int) $connection->fetchOne('SELECT max(id) FROM director');
    }

    private function assign(Teacher $teacher, array $input): int
    {
        $command = (new Application(static::$kernel))->find('app:admin:assign');

        return (new CommandTester($command))->execute(['email' => $teacher->getEmail()] + $input);
    }

    private function roleOf(Teacher $teacher, ?Organization $actingFor = null): array
    {
        $this->request('GET', '/api/get/role', $teacher, $actingFor);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    /**
     * Read past the entity, so that a JSON object instead of a list shows up.
     *
     * @return string[]
     */
    private function storedRoles(Teacher $teacher): array
    {
        $json = $this->em->getConnection()->fetchOne('SELECT roles FROM teacher WHERE id = ?', [$teacher->getId()]);
        self::assertStringStartsWith('[', $json);

        return json_decode($json, true);
    }

    /**
     * @return int[]
     */
    private function administered(Teacher $teacher): array
    {
        return $this->em->getConnection()->fetchFirstColumn(
            'SELECT organization_id FROM organization_admin WHERE teacher_id = ? ORDER BY organization_id',
            [$teacher->getId()]
        );
    }

    private function request(string $method, string $path, Teacher $as, ?Organization $actingFor = null, ?array $body = null): void
    {
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(JWTTokenManagerInterface::class)->create($as),
        ];
        if (null !== $actingFor) {
            $headers['HTTP_X_ORGANIZATION_ID'] = (string) $actingFor->getId();
        }

        // The first request would otherwise reuse the entities built above.
        $this->em->clear();
        $this->client->request($method, $path, [], [], $headers, null === $body ? null : json_encode($body));
    }

    /**
     * @param string[]    $roles
     * @param Institute[] $workplaces
     */
    private function teacher(string $email, array $roles, array $workplaces): Teacher
    {
        $teacher = $this->save((new Teacher())->setEmail($email)->setFirstName('Test')->setLastName('Person')->setRoles($roles));
        foreach ($workplaces as $institute) {
            $this->save((new TeacherOrganization())
                ->setTeacher($teacher)
                ->setOrganization($institute->getOrganization())
                ->setInstitute($institute)
                ->setRegular(true));
        }

        return $teacher;
    }

    private function makeAdmin(Teacher $teacher, Organization $organization): void
    {
        $this->save(new OrganizationAdmin($teacher, $organization));
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function save(object $entity): object
    {
        $this->em->persist($entity);
        $this->em->flush();

        return $entity;
    }
}
