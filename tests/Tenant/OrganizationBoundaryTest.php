<?php

namespace App\Tests\Tenant;

use App\Entity\Expert;
use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Teacher;
use App\Entity\TeacherOrganization;
use App\Tenant\OrganizationContext;
use App\Tenant\OrganizationOwnedInterface;
use App\Tenant\OrganizationOwnedRepositoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Ids of another organization, sent by someone acting for their own.
 *
 * The person who matters most here is admin of Alpha and also director and
 * expert in Beta: their own Beta records are loaded before the organization
 * filter is on, so a lookup by id could find them in memory.
 */
class OrganizationBoundaryTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    private Organization $orgA;
    private Organization $orgB;
    private Institute $instituteA;
    private Institute $instituteB;
    private Teacher $adminA;
    private Teacher $mixed;
    private Teacher $adminBoth;
    private Teacher $super;
    private Teacher $teacherB;
    private int $directorB;
    private int $expertB;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->executeStatement(
            'TRUNCATE director, expert, institute_answer, years, teacher_organization, institute, position, teacher, organization RESTART IDENTITY CASCADE'
        );

        $this->orgA = $this->save((new Organization())->setName('Alpha'));
        $this->orgB = $this->save((new Organization())->setName('Beta'));
        $this->instituteA = $this->save((new Institute())->setName('Institute A')->setOrganization($this->orgA));
        $this->instituteB = $this->save((new Institute())->setName('Institute B')->setOrganization($this->orgB));

        $this->adminA = $this->teacher('admin-a@example.test', ['ROLE_TEACHER'], [$this->instituteA]);
        $this->save(new OrganizationAdmin($this->adminA, $this->orgA));

        $this->mixed = $this->teacher('mixed@example.test', ['ROLE_TEACHER', 'ROLE_DIRECTOR', 'ROLE_EXPERT'], [$this->instituteA, $this->instituteB]);
        $this->save(new OrganizationAdmin($this->mixed, $this->orgA));
        $this->directorB = $this->director($this->mixed, $this->instituteB);
        $expert = (new Expert())->setTeacher($this->mixed)->setJobTitle('Expert of Beta');
        $expert->setOrganization($this->orgB);
        $this->expertB = $this->save($expert)->getId();

        $this->adminBoth = $this->teacher('both@example.test', ['ROLE_TEACHER'], [$this->instituteA]);
        $this->save(new OrganizationAdmin($this->adminBoth, $this->orgA));
        $this->save(new OrganizationAdmin($this->adminBoth, $this->orgB));

        $this->super = $this->teacher('super@example.test', [OrganizationContext::ROLE_CROSS_ORGANIZATION], []);
        $this->teacherB = $this->teacher('teacher-b@example.test', ['ROLE_TEACHER'], [$this->instituteB]);
    }

    public function testDirectorOfAnotherOrganizationCannotBeRemoved(): void
    {
        foreach ([$this->adminA, $this->mixed, $this->adminBoth] as $admin) {
            $this->request('DELETE', '/api/admin/director/'.$this->directorB, $admin, $this->orgA);

            self::assertResponseStatusCodeSame(404, $admin->getEmail());
            self::assertSame(1, $this->value('SELECT count(*) FROM director'));
            self::assertContains('ROLE_DIRECTOR', $this->storedRoles($this->mixed));
        }
    }

    public function testDirectorIsRemovedByWhoeverAdministersTheOrganization(): void
    {
        $second = $this->director($this->mixed, $this->instituteB);

        $this->request('DELETE', '/api/admin/director/'.$second, $this->adminBoth, $this->orgB);
        self::assertSame('true', $this->client->getResponse()->getContent());
        self::assertContains('ROLE_DIRECTOR', $this->storedRoles($this->mixed));

        // A super admin does not have to choose an organization.
        $this->request('DELETE', '/api/admin/director/'.$this->directorB, $this->super);
        self::assertSame('true', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->value('SELECT count(*) FROM director'));
        self::assertNotContains('ROLE_DIRECTOR', $this->storedRoles($this->mixed));
    }

    public function testInstituteOfAnotherOrganizationIsOutOfReach(): void
    {
        foreach ([$this->adminA, $this->mixed, $this->adminBoth] as $admin) {
            $path = '/api/admin/institutes/'.$this->instituteB->getId();
            $this->request('PUT', $path, $admin, $this->orgA, ['name' => 'Hijacked']);
            self::assertResponseStatusCodeSame(404, $admin->getEmail());
            $this->request('DELETE', $path, $admin, $this->orgA);
            self::assertResponseStatusCodeSame(404, $admin->getEmail());
            $this->request('GET', '/api/admin/institute/awards/'.$this->instituteB->getId(), $admin, $this->orgA);
            self::assertResponseStatusCodeSame(404, $admin->getEmail());

            $this->request('POST', '/api/admin/director', $admin, $this->orgA, [
                'teacherId' => $this->teacherB->getId(),
                'instituteId' => $this->instituteB->getId(),
            ]);
            self::assertSame('false', $this->client->getResponse()->getContent());
        }

        self::assertSame('Institute B', $this->value('SELECT name FROM institute WHERE id = ?', [$this->instituteB->getId()]));
        self::assertSame(1, $this->value('SELECT count(*) FROM director'));
    }

    public function testInstituteIsEditedInItsOwnOrganization(): void
    {
        $path = '/api/admin/institutes/'.$this->instituteB->getId();
        foreach ([[$this->adminBoth, $this->orgB], [$this->super, $this->orgB], [$this->super, null]] as $i => [$admin, $actingFor]) {
            $this->request('PUT', $path, $admin, $actingFor, ['name' => 'Renamed '.$i]);
            self::assertResponseIsSuccessful();
            self::assertSame('Renamed '.$i, $this->value('SELECT name FROM institute WHERE id = ?', [$this->instituteB->getId()]));
        }
    }

    public function testExpertOfAnotherOrganizationIsOutOfReach(): void
    {
        foreach ([$this->adminA, $this->mixed] as $admin) {
            $this->request('PUT', '/api/admin/experts/'.$this->expertB, $admin, $this->orgA, ['jobTitle' => 'Hijacked']);
            self::assertResponseStatusCodeSame(404, $admin->getEmail());
            $this->request('DELETE', '/api/admin/experts/'.$this->expertB, $admin, $this->orgA);
            self::assertResponseStatusCodeSame(404, $admin->getEmail());
        }
        self::assertSame('Expert of Beta', $this->value('SELECT job_title FROM expert'));

        $this->request('PUT', '/api/admin/experts/'.$this->expertB, $this->adminBoth, $this->orgB, ['jobTitle' => 'Renamed']);
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $this->value('SELECT job_title FROM expert'));
    }

    public function testOnlySomeoneWorkingThereBecomesAnExpert(): void
    {
        $body = ['teacherId' => $this->teacherB->getId(), 'jobTitle' => 'Expert'];

        $this->request('POST', '/api/admin/experts', $this->adminA, $this->orgA, $body);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->value('SELECT count(*) FROM expert'));
        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($this->teacherB));

        $this->request('POST', '/api/admin/experts', $this->super, $this->orgB, $body);
        self::assertResponseIsSuccessful();
        self::assertSame($this->orgB->getId(), $this->value('SELECT organization_id FROM expert WHERE teacher_id = ?', [$this->teacherB->getId()]));
    }

    public function testInstituteAwardOfAnotherOrganizationCannotBeFrozen(): void
    {
        // Alpha has no current year, so the year does not narrow anything.
        $award = $this->instituteAward($this->instituteB, null);
        $this->freeze($award, $this->adminA, $this->orgA);
        self::assertTrue($this->isActive($award));

        // Nor does it help when the award carries the year of Alpha.
        $award = $this->instituteAward($this->instituteB, $this->currentYear($this->orgA));
        $this->freeze($award, $this->adminA, $this->orgA);
        self::assertTrue($this->isActive($award));

        $this->freeze($this->instituteAward($this->instituteA, null), $this->adminBoth, $this->orgB);
        self::assertSame(0, $this->value('SELECT count(*) FROM institute_answer WHERE NOT active'));
    }

    public function testInstituteAwardIsFrozenInItsOwnOrganization(): void
    {
        $award = $this->instituteAward($this->instituteB, $this->currentYear($this->orgB));

        $this->freeze($award, $this->adminBoth, $this->orgB);
        self::assertFalse($this->isActive($award));

        $this->request('PUT', '/api/admin/institute/awards/active', $this->super, null, ['idBag' => [$award]]);
        self::assertTrue($this->isActive($award));
    }

    public function testDirectorActsOnlyInTheOrganizationOfTheirInstitute(): void
    {
        $award = $this->instituteAward($this->instituteB, $this->currentYear($this->orgA));
        $awardPath = '/api/director/institute/awards/'.$award;

        $this->request('GET', '/api/director/institute', $this->mixed, $this->orgA);
        self::assertResponseStatusCodeSame(403);
        $this->request('DELETE', '/api/director/institute/teacher/'.$this->teacherB->getId(), $this->mixed, $this->orgA);
        self::assertResponseStatusCodeSame(403);
        $this->request('PUT', '/api/director/institute/answers/'.$award, $this->mixed, $this->orgA);
        self::assertResponseStatusCodeSame(403);
        $this->request('PATCH', $awardPath.'/freeze', $this->mixed, $this->orgA, ['active' => false]);
        self::assertResponseStatusCodeSame(403);
        $this->request('DELETE', $awardPath, $this->mixed, $this->orgA);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isActive($award));

        $this->request('GET', '/api/director/institute', $this->mixed, $this->orgB);
        self::assertResponseIsSuccessful();
        self::assertSame('Institute B', json_decode($this->client->getResponse()->getContent(), true)['name']);

        $own = $this->instituteAward($this->instituteB, $this->currentYear($this->orgB));
        $this->request('PATCH', '/api/director/institute/awards/'.$own.'/freeze', $this->mixed, $this->orgB, ['active' => false]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->isActive($own));
    }

    public function testDirectorOfTwoInstitutesGetsTheOneOfTheChosenOrganization(): void
    {
        $this->director($this->mixed, $this->instituteA);

        foreach ([[$this->orgA, 'Institute A'], [$this->orgB, 'Institute B']] as [$actingFor, $name]) {
            $this->request('GET', '/api/director/institute', $this->mixed, $actingFor);
            self::assertResponseIsSuccessful();
            self::assertSame($name, json_decode($this->client->getResponse()->getContent(), true)['name']);
        }
    }

    public function testExpertAssessesOnlyInTheirOrganization(): void
    {
        $this->currentYear($this->orgA);
        $this->currentYear($this->orgB);
        $adjust = fn (Institute $institute) => ['targetType' => 'institute', 'targetId' => $institute->getId(), 'points' => 5, 'reason' => 'x'];

        $this->request('POST', '/api/expert/adjustment', $this->mixed, $this->orgA, $adjust($this->instituteA));
        self::assertResponseStatusCodeSame(403);
        $this->request('POST', '/api/expert/adjustment', $this->mixed, $this->orgB, $adjust($this->instituteA));
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->value('SELECT count(*) FROM expert_adjustment'));

        $this->request('POST', '/api/expert/adjustment', $this->mixed, $this->orgB, $adjust($this->instituteB));
        self::assertResponseIsSuccessful();
        self::assertSame($this->orgB->getId(), $this->value('SELECT organization_id FROM expert_adjustment'));

        $this->request('GET', '/api/expert/dashboard', $this->mixed, $this->orgB);
        self::assertResponseIsSuccessful();
    }

    public function testRolesAreThoseHeldInTheChosenOrganization(): void
    {
        // Mixed is admin of Alpha, director and expert in Beta.
        self::assertSame(['admin', 'teacher'], $this->role($this->mixed, $this->orgA)['roles']);
        self::assertSame(['director', 'expert', 'teacher'], $this->role($this->mixed, $this->orgB)['roles']);
        self::assertSame(['teacher'], $this->role($this->mixed)['roles']);
    }

    public function testDirectorWithoutTheTeacherRoleIsATeacherElsewhere(): void
    {
        // Appointing a director used to replace every other role.
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR'], [$this->instituteA]);
        $this->director($director, $this->instituteB);

        self::assertSame('director', $this->role($director, $this->orgB)['role']);
        foreach ([$this->orgA, null] as $actingFor) {
            $answer = $this->role($director, $actingFor);
            self::assertSame('teacher', $answer['role']);
            self::assertSame(['teacher'], $answer['roles']);
        }
    }

    public function testDirectorOfASingleOrganizationNeedsNoHeader(): void
    {
        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR'], []);
        $this->director($director, $this->instituteB);
        $this->currentYear($this->orgB);

        $answer = $this->role($director);
        self::assertSame('director', $answer['role']);
        self::assertSame('Beta', $answer['organization']['name']);

        foreach (['/api/director/institute', '/api/director/institute/answers', '/api/director/institute/awards'] as $path) {
            $this->request('GET', $path, $director);
            self::assertResponseIsSuccessful($path);
        }
    }

    public function testOrganizationsSomeoneIsResponsibleForComeFirst(): void
    {
        $orgC = $this->save((new Organization())->setName('Gamma'));
        $instituteC = $this->save((new Institute())->setName('Institute C')->setOrganization($orgC));

        $director = $this->teacher('director@example.test', ['ROLE_DIRECTOR'], [$this->instituteA, $this->instituteB, $instituteC]);
        $this->director($director, $instituteC);
        $admin = $this->teacher('admin-c@example.test', ['ROLE_TEACHER'], [$this->instituteA, $this->instituteB, $instituteC]);
        $this->save(new OrganizationAdmin($admin, $orgC));
        $expert = $this->teacher('expert@example.test', ['ROLE_EXPERT'], [$this->instituteA, $this->instituteB]);
        $this->em->getConnection()->insert('expert', ['teacher_id' => $expert->getId(), 'organization_id' => $orgC->getId(), 'job_title' => 'x']);
        $this->director($this->super, $instituteC);
        $teacher = $this->teacher('plain@example.test', ['ROLE_TEACHER'], [$this->instituteA, $this->instituteB, $instituteC]);

        $names = fn (Teacher $who, ?Organization $actingFor = null) => array_column($this->role($who, $actingFor)['organizations'], 'name');

        foreach ([$director, $admin, $expert, $this->super] as $who) {
            foreach ([null, $this->orgA] as $actingFor) {
                self::assertSame(['Gamma', 'Alpha', 'Beta'], $names($who, $actingFor), $who->getEmail());
            }
        }
        self::assertSame(['Alpha', 'Beta', 'Gamma'], $names($teacher));
    }

    public function testEveryPlaceWhereSomeoneActsIsOfferedWhicheverIsChosen(): void
    {
        $orgC = $this->save((new Organization())->setName('Gamma'));
        $instituteC = $this->save((new Institute())->setName('Institute C')->setOrganization($orgC));
        $person = $this->teacher('person@example.test', ['ROLE_DIRECTOR', 'ROLE_EXPERT'], []);
        $this->director($person, $this->instituteB);
        $this->director($person, $instituteC);
        $expert = (new Expert())->setTeacher($person)->setJobTitle('x');
        $expert->setOrganization($this->orgA);
        $this->save($expert);

        foreach ([null, $this->orgA, $this->orgB, $orgC] as $actingFor) {
            $this->request('GET', '/api/get/role', $person, $actingFor);
            $answer = json_decode($this->client->getResponse()->getContent(), true);
            self::assertSame(['Alpha', 'Beta', 'Gamma'], array_column($answer['organizations'], 'name'));
        }
    }

    public function testEveryOrganizationOwnedEntityIsLookedUpThroughTheFilter(): void
    {
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if (is_a($metadata->getName(), OrganizationOwnedInterface::class, true)) {
                self::assertContains(
                    OrganizationOwnedRepositoryTrait::class,
                    class_uses($this->em->getRepository($metadata->getName())),
                    $metadata->getName()
                );
            }
        }
    }

    public function testAdminRoleIsNeverStoredOnTheAccount(): void
    {
        $teacher = (new Teacher())->setRoles(['ROLE_ADMIN', 'ROLE_TEACHER', 'ROLE_SUPER_ADMIN']);

        self::assertSame(['ROLE_TEACHER', 'ROLE_SUPER_ADMIN'], $teacher->getRoles());
    }

    private function role(Teacher $teacher, ?Organization $actingFor = null): array
    {
        $this->request('GET', '/api/get/role', $teacher, $actingFor);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function freeze(int $award, Teacher $as, Organization $actingFor): void
    {
        $this->request('PUT', '/api/admin/institute/awards/freeze', $as, $actingFor, ['idBag' => [$award]]);
        self::assertResponseIsSuccessful();
    }

    private function isActive(int $award): bool
    {
        return (bool) $this->value('SELECT active FROM institute_answer WHERE id = ?', [$award]);
    }

    private function instituteAward(Institute $institute, ?int $yearId): int
    {
        return $this->value(
            "INSERT INTO institute_answer (institute_id, academic_year_id, link, active) VALUES (?, ?, 'x', true) RETURNING id",
            [$institute->getId(), $yearId]
        );
    }

    private function currentYear(Organization $organization): int
    {
        return $this->value(
            "INSERT INTO years (name, is_current, is_locked, organization_id) VALUES ('2026', true, false, ?) RETURNING id",
            [$organization->getId()]
        );
    }

    private function director(Teacher $teacher, Institute $institute): int
    {
        return $this->value('INSERT INTO director (teacher_id, institute_id) VALUES (?, ?) RETURNING id', [$teacher->getId(), $institute->getId()]);
    }

    private function value(string $sql, array $parameters = []): mixed
    {
        return $this->em->getConnection()->fetchOne($sql, $parameters);
    }

    /**
     * @return string[]
     */
    private function storedRoles(Teacher $teacher): array
    {
        return json_decode($this->value('SELECT roles FROM teacher WHERE id = ?', [$teacher->getId()]), true);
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
