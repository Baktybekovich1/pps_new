<?php

namespace App\Tests\Admin;

use App\Dto\Admin\UserRolesDto;
use App\Entity\Expert;
use App\Entity\ExpertAdjustment;
use App\Entity\Institute;
use App\Entity\Organization;
use App\Entity\OrganizationAdmin;
use App\Entity\Teacher;
use App\Entity\TeacherAnswer;
use App\Repository\BilimtrackLinkRequestRepository;
use App\Service\Admin\UserRolesService;
use App\Service\Bilimtrack\BilimtrackProfile;
use App\Tenant\OrganizationContext;
use App\Tests\Bilimtrack\BilimtrackTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The super admin's page: who holds which role, and who from Bilimtrack is who.
 */
class AdminUsersTest extends BilimtrackTestCase
{
    private const SUPER = OrganizationContext::ROLE_CROSS_ORGANIZATION;

    private Teacher $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->enableReboot();
        $this->super = $this->teacher('super@example.test', 'Главный', 'Админ', 1);
        $this->super->setRoles(['ROLE_TEACHER', self::SUPER]);
        $this->em->flush();
    }

    // --- Access ---

    public function testOnlySuperAdminSeesUsers(): void
    {
        $admin = $this->teacher('admin@example.test', 'Админов', 'Админ');
        $this->em->persist(new OrganizationAdmin($admin, $this->muit));
        $this->em->flush();
        $teacher = $this->teacher('teacher@example.test', 'Простой', 'Человек');

        foreach ([
            ['GET', '/api/admin/users', null],
            ['PUT', '/api/admin/users/'.$teacher->getId().'/roles', $this->roles(['isSuperAdmin' => true])],
            ['GET', '/api/admin/link-requests', null],
            ['POST', '/api/admin/link-requests/1/resolve', ['teacherId' => null]],
        ] as [$method, $path, $body]) {
            $this->request($method, $path, $body, $admin, $this->muit);
            self::assertResponseStatusCodeSame(403, $path);
            $this->request($method, $path, $body, $teacher);
            self::assertResponseStatusCodeSame(403, $path);
            $this->client->request($method, $path);
            self::assertResponseStatusCodeSame(401, $path);
        }
        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($teacher));
    }

    // --- The list ---

    public function testUserIsListedWithEveryRole(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан', 7);
        $this->workplace($person, $this->comtehnoUnit);
        $this->workplace($person, $this->muitUnit);
        $this->save($person, $this->roles([
            'adminOrganizationIds' => [$this->unmapped->getId()],
            'directorInstituteIds' => [$this->muitUnit->getId()],
            'expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => 'Библиотекарь'],
        ]));

        // The chosen organization does not narrow the page.
        foreach ([null, $this->comtehno] as $actingFor) {
            $list = $this->users([], $actingFor);
            self::assertSame(2, $list['total']);
            self::assertSame([
                'id' => $person->getId(),
                'fullName' => 'Асанов Асан Прежнее',
                'email' => 'person@example.test',
                'linked' => true,
                'organizations' => [
                    ['id' => $this->comtehno->getId(), 'name' => 'Комтехно'],
                    ['id' => $this->muit->getId(), 'name' => 'МУИТ'],
                ],
                'isSuperAdmin' => false,
                'adminOrganizationIds' => [$this->unmapped->getId()],
                'directorInstituteIds' => [$this->muitUnit->getId()],
                'expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => 'Библиотекарь'],
            ], $list['items'][0]);
            self::assertTrue($list['items'][1]['isSuperAdmin']);
            self::assertNull($list['items'][1]['expert']);
            self::assertSame([], $list['items'][1]['organizations']);
        }
    }

    public function testSearchIgnoresCaseAndFiltersByOrganization(): void
    {
        $this->workplace($this->teacher('First@example.test', 'Өмүрзаков', 'Канат'), $this->muitUnit);
        $this->workplace($this->teacher('second_x@example.test', 'Өмүрзаков', 'Бакыт'), $this->comtehnoUnit);
        $this->teacher('secondyx@example.test', 'Другой', 'Человек');

        self::assertSame(['second_x@example.test', 'First@example.test'], $this->found(['search' => 'өМҮРЗАКОВ']));
        self::assertSame(['First@example.test'], $this->found(['search' => ' канат  өмүр']));
        self::assertSame(['First@example.test'], $this->found(['search' => 'fIRST@']));
        self::assertSame(['First@example.test'], $this->found(['search' => 'өмүрзаков', 'organizationId' => $this->muit->getId()]));
        self::assertSame(['second_x@example.test'], $this->found(['organizationId' => $this->comtehno->getId()]));

        // Wildcards are ordinary characters.
        self::assertSame(['second_x@example.test'], $this->found(['search' => 'second_x']));
        self::assertSame([], $this->found(['search' => '%']));
        self::assertSame([], $this->found(['search' => '\\']));
        self::assertSame(4, $this->users(['organizationId' => ''])['total']);
    }

    public function testInvalidOrganizationInTheFilterIsRefused(): void
    {
        foreach (['abc', '0', '-1', '1.5', '99999999999', ['1']] as $invalid) {
            $this->request('GET', '/api/admin/users?'.http_build_query(['organizationId' => $invalid]));
            $this->assertRefused(422);
        }
    }

    public function testListIsPagedWithAFixedNumberOfQueries(): void
    {
        for ($i = 0; $i < 52; ++$i) {
            $person = $this->teacher(sprintf('p%02d@example.test', $i), sprintf('Я%02d', $i), 'Имя');
            $this->workplace($person, $this->muitUnit);
        }

        self::assertSame(1, $this->users(['search' => 'p00@'])['total']);
        $few = $this->queries();
        self::assertGreaterThan(0, $few);

        $first = $this->users(['search' => 'example']);
        self::assertSame($few, $this->queries());
        self::assertCount(50, $first['items']);
        self::assertSame(53, $first['total']);

        $second = $this->users(['page' => 2]);
        self::assertCount(3, $second['items']);
        self::assertSame(53, $second['total']);
        self::assertSame([], array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')));
    }

    // --- Roles ---

    public function testRolesAreSavedTogether(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->workplace($person, $this->muitUnit);
        $second = $this->institute('Второй институт', $this->muit, null);
        $this->em->flush();

        // Acting for another organization changes nothing.
        $item = $this->save($person, $this->roles([
            'isSuperAdmin' => true,
            'adminOrganizationIds' => [$this->muit->getId(), $this->comtehno->getId(), $this->muit->getId()],
            'directorInstituteIds' => [$this->muitUnit->getId(), $second->getId()],
            'expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => ' Библиотекарь '],
        ]), $this->comtehno);

        self::assertTrue($item['isSuperAdmin']);
        self::assertSame([$this->comtehno->getId(), $this->muit->getId()], $item['adminOrganizationIds']);
        self::assertSame([$this->muitUnit->getId(), $second->getId()], $item['directorInstituteIds']);
        self::assertSame(['organizationId' => $this->muit->getId(), 'jobTitle' => 'Библиотекарь'], $item['expert']);
        self::assertEqualsCanonicalizing(['ROLE_TEACHER', self::SUPER, 'ROLE_DIRECTOR', 'ROLE_EXPERT'], $this->storedRoles($person));
        self::assertSame($this->muit->getId(), $this->db->fetchOne('SELECT organization_id FROM expert'));

        $kept = $this->db->fetchOne('SELECT id FROM director WHERE institute_id = ?', [$second->getId()]);
        $item = $this->save($person, $this->roles([
            'adminOrganizationIds' => [$this->comtehno->getId()],
            'directorInstituteIds' => [$second->getId()],
        ]));

        self::assertFalse($item['isSuperAdmin']);
        self::assertSame([$this->comtehno->getId()], $item['adminOrganizationIds']);
        self::assertSame([$second->getId()], $item['directorInstituteIds']);
        self::assertNull($item['expert']);
        self::assertSame(['ROLE_TEACHER', 'ROLE_DIRECTOR'], $this->storedRoles($person));
        self::assertSame([$kept], $this->db->fetchFirstColumn('SELECT id FROM director'));
        self::assertSame(0, $this->rows('expert'));

        $this->save($person, $this->roles());
        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($person));
        self::assertSame(0, $this->rows('organization_admin'));
    }

    public function testStoredRolesFollowTheRows(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $person->setRoles(['ROLE_ADMIN', 'ROLE_DIRECTOR', 'ROLE_EXPERT']);
        $this->em->flush();

        $this->save($person, $this->roles());

        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($person));
    }

    public function testCannotRemoveOwnSuperAdmin(): void
    {
        $this->refuse($this->super, $this->roles(['adminOrganizationIds' => [$this->muit->getId()]]), 422);
        self::assertSame(['ROLE_TEACHER', self::SUPER], $this->storedRoles($this->super));
        self::assertSame(0, $this->rows('organization_admin'));

        $this->save($this->super, $this->roles(['isSuperAdmin' => true, 'adminOrganizationIds' => [$this->muit->getId()]]));
        self::assertSame(1, $this->rows('organization_admin'));
    }

    public function testSuperAdminDemotedMeanwhileCannotSaveRoles(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        // Checked at the door as a super admin, demoted by another one since.
        $this->db->executeStatement("UPDATE teacher SET roles = '[\"ROLE_TEACHER\"]' WHERE id = ?", [$this->super->getId()]);

        try {
            static::getContainer()->get(UserRolesService::class)->update(
                $person->getId(),
                UserRolesDto::fromJson((string) json_encode($this->roles(['isSuperAdmin' => true]))),
                $this->super
            );
            self::fail('Saved by someone who is no longer a super admin.');
        } catch (HttpExceptionInterface $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($person));
    }

    public function testSavingWaitsForAChangeOfTheActorsOwnRoles(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $other = DriverManager::getConnection($this->db->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM teacher WHERE id = ? FOR UPDATE', [$this->super->getId()]);
        $this->db->executeStatement("SET lock_timeout = '200ms'");

        try {
            static::getContainer()->get(UserRolesService::class)->update(
                $person->getId(),
                UserRolesDto::fromJson((string) json_encode($this->roles())),
                $this->super
            );
            self::fail('The row of the acting super admin was not locked.');
        } catch (DriverException $e) {
            self::assertSame('55P03', $e->getSQLState());
        } finally {
            $other->rollBack();
            $other->close();
        }
    }

    public function testOrganizationDeletedMeanwhileAsksToRetry(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->rival('DELETE FROM organization WHERE id = ?', [$this->unmapped->getId()]);

        $this->refuse($person, $this->roles(['isSuperAdmin' => true, 'adminOrganizationIds' => [$this->unmapped->getId()]]), 409);

        self::assertStringContainsString('Повторите попытку', $this->answer()['error']);
        $this->assertNothingSaved($person);
    }

    public function testDirectorMustWorkInThatOrganization(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->workplace($person, $this->comtehnoUnit);

        $this->refuse($person, $this->roles([
            'isSuperAdmin' => true,
            'adminOrganizationIds' => [$this->muit->getId()],
            'directorInstituteIds' => [$this->comtehnoUnit->getId(), $this->muitUnit->getId()],
        ]), 422);
        $this->assertNothingSaved($person);

        $this->refuse($person, $this->roles([
            'adminOrganizationIds' => [$this->muit->getId()],
            'expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => 'Эксперт'],
        ]), 422);
        $this->assertNothingSaved($person);
    }

    public function testRolesHeldOutsideTheWorkplacesMayStay(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->directorRow($person, $this->muitUnit);
        $this->expert($person, $this->muit);

        $item = $this->save($person, $this->roles([
            'adminOrganizationIds' => [$this->comtehno->getId()],
            'directorInstituteIds' => [$this->muitUnit->getId()],
            'expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => 'Новое название'],
        ]));

        self::assertSame([$this->muitUnit->getId()], $item['directorInstituteIds']);
        self::assertSame('Новое название', $item['expert']['jobTitle']);
        self::assertSame([$this->comtehno->getId()], $item['adminOrganizationIds']);
    }

    public function testExpertWithoutAnOrganizationMayStay(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $newcomer = $this->teacher('new@example.test', 'Новый', 'Человек');
        $this->expert($person, null);
        $archived = $this->roles(['expert' => ['organizationId' => null, 'jobTitle' => 'Эксперт']]);

        self::assertSame(['organizationId' => null, 'jobTitle' => 'Эксперт'], $this->save($person, $archived)['expert']);
        $this->refuse($newcomer, $archived, 422);
    }

    public function testUnknownIdsAndMalformedBodiesAreRefused(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->workplace($person, $this->muitUnit);
        $muit = $this->muit->getId();

        foreach ([
            ['adminOrganizationIds' => [$muit, 999]],
            ['adminOrganizationIds' => [99999999999]],
            ['adminOrganizationIds' => [(string) $muit]],
            ['adminOrganizationIds' => null],
            ['directorInstituteIds' => [999]],
            ['directorInstituteIds' => 'all'],
            ['expert' => ['organizationId' => 999, 'jobTitle' => 'Эксперт']],
            ['expert' => ['organizationId' => $muit, 'jobTitle' => ' ']],
            ['expert' => ['organizationId' => $muit, 'jobTitle' => str_repeat('я', 256)]],
            ['expert' => ['organizationId' => $muit]],
            ['expert' => false],
            ['isSuperAdmin' => 'false'],
        ] as $broken) {
            $this->refuse($person, $this->roles($broken + ['isSuperAdmin' => true]), 422);
        }
        // An absent key must not be read as "take the role away".
        foreach (array_keys($this->roles()) as $key) {
            $this->refuse($person, array_diff_key($this->roles(), [$key => true]), 422);
        }
        $this->refuse($person, null, 422);
        $this->assertNothingSaved($person);

        $this->request('PUT', '/api/admin/users/999/roles', $this->roles());
        $this->assertRefused(404);
    }

    public function testExpertWithAdjustmentsCannotBeRemoved(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->workplace($person, $this->muitUnit);
        $this->workplace($person, $this->comtehnoUnit);
        $expert = $this->expert($person, $this->muit);
        $this->em->persist((new ExpertAdjustment())
            ->setExpert($expert)->setTargetTeacher($this->super)->setPoints(5)->setReason('Причина')
            ->setIsActive(false)->setOrganization($this->muit));
        $this->em->flush();

        $this->refuse($person, $this->roles(['adminOrganizationIds' => [$this->muit->getId()]]), 422);
        self::assertStringContainsString('корректировки баллов', $this->answer()['error']);
        // Moving the expert away would orphan the adjustments just the same.
        $this->refuse($person, $this->roles(['expert' => ['organizationId' => $this->comtehno->getId(), 'jobTitle' => 'Эксперт']]), 422);

        self::assertSame(1, $this->rows('expert_adjustment'));
        self::assertSame($this->muit->getId(), $this->db->fetchOne('SELECT organization_id FROM expert'));
        self::assertSame(0, $this->rows('organization_admin'));
        self::assertContains('ROLE_EXPERT', $this->storedRoles($person));

        $this->save($person, $this->roles(['expert' => ['organizationId' => $this->muit->getId(), 'jobTitle' => 'Другое']]));
    }

    public function testExpertWithoutAdjustmentsMovesToAnotherWorkplace(): void
    {
        $person = $this->teacher('person@example.test', 'Асанов', 'Асан');
        $this->workplace($person, $this->comtehnoUnit);
        $this->expert($person, $this->muit);

        $item = $this->save($person, $this->roles(['expert' => ['organizationId' => $this->comtehno->getId(), 'jobTitle' => 'Эксперт']]));

        self::assertSame($this->comtehno->getId(), $item['expert']['organizationId']);
        self::assertSame(1, $this->rows('expert'));
    }

    // --- Link requests ---

    public function testLinkRequestsShowTheCandidates(): void
    {
        $same = $this->teacher('old@example.test', 'Новиков', 'Петр');
        $byEmail = $this->teacher('NEW@example.test', 'Иной', 'Человек');
        $this->teacher('linked@example.test', 'Новиков', 'Пётр', 55);
        $this->teacher('else@example.test', 'Посторонний', 'Человек');
        $this->answers($same, 2);
        $this->linkRequest();

        $this->request('GET', '/api/admin/link-requests', null, null, $this->comtehno);
        self::assertResponseIsSuccessful();
        [$request] = $this->answer();

        self::assertSame('Новиков Пётр', $request['fullName']);
        self::assertSame('new@example.test', $request['email']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $request['createdAt']));
        self::assertSame([
            ['teacherId' => $same->getId(), 'fullName' => 'Новиков Петр Прежнее', 'email' => 'old@example.test', 'answers' => 2, 'rights' => []],
            ['teacherId' => $byEmail->getId(), 'fullName' => 'Иной Человек Прежнее', 'email' => 'NEW@example.test', 'answers' => 0, 'rights' => []],
        ], $request['candidates']);
    }

    public function testCandidatesShowTheRightsThatComeWithTheAccount(): void
    {
        $powerful = $this->teacher('a@example.test', 'Новиков', 'Петр');
        $powerful->setRoles(['ROLE_TEACHER', self::SUPER]);
        $this->em->persist(new OrganizationAdmin($powerful, $this->comtehno));
        $this->em->persist(new OrganizationAdmin($powerful, $this->muit));
        $this->em->flush();
        $this->directorRow($powerful, $this->muitUnit);
        $this->directorRow($powerful, $this->muitUnit);
        $this->expert($powerful, $this->muit);
        $this->expert($this->teacher('b@example.test', 'Новиков', 'Пётр'), null);
        $this->linkRequest();

        // The chosen organization hides nothing.
        $this->request('GET', '/api/admin/link-requests', null, null, $this->comtehno);
        $queries = $this->queries();
        self::assertSame([
            ['Суперадмин', 'Админ: Комтехно', 'Админ: МУИТ', 'Директор: Институт, МУИТ', 'Эксперт: МУИТ'],
            ['Эксперт'],
        ], array_column($this->answer()[0]['candidates'], 'rights'));

        $this->db->executeStatement(
            "INSERT INTO teacher (email, roles, last_name, first_name)
             SELECT 'c' || n || '@example.test', '[\"ROLE_TEACHER\"]', 'Новиков', 'Пётр' FROM generate_series(1, 20) n"
        );
        $this->request('GET', '/api/admin/link-requests', null, null, $this->comtehno);
        self::assertCount(22, $this->answer()[0]['candidates']);
        self::assertSame($queries, $this->queries());
    }

    public function testRequestOfALinkedPersonIsNotListed(): void
    {
        $this->teacher('old@example.test', 'Новиков', 'Петр');
        $this->teacher('mine@example.test', 'Новиков', 'Пётр', 100);
        $this->linkRequest();
        $this->pendingRequestOf(101);

        $this->request('GET', '/api/admin/link-requests');

        self::assertSame(['Другой Человек'], array_column($this->answer(), 'fullName'));
    }

    public function testResolveLinksExistingTeacher(): void
    {
        $candidate = $this->teacher('old@example.test', 'Новиков', 'Петр');
        $id = $this->linkRequest();

        $this->resolve($id, ['teacherId' => $candidate->getId()]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(100, $this->column($candidate, 'bilimtrack_user_id'));
        self::assertSame('old@example.test', $this->column($candidate, 'email'));
        self::assertSame(0, $this->rows('bilimtrack_link_request'));
        self::assertSame(2, $this->rows('teacher'));

        $this->resolve($id, ['teacherId' => null]);
        $this->assertRefused(409);
        self::assertSame(2, $this->rows('teacher'));
    }

    public function testResolveWithNullCreatesTeacher(): void
    {
        $candidate = $this->teacher('old@example.test', 'Новиков', 'Петр');

        $this->resolve($this->linkRequest(), ['teacherId' => null]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->column($candidate, 'bilimtrack_user_id'));
        self::assertSame('new@example.test', $this->db->fetchOne('SELECT email FROM teacher WHERE bilimtrack_user_id = 100'));
        self::assertSame(0, $this->rows('bilimtrack_link_request'));
    }

    public function testResolveRefusesAlreadyLinkedTeacher(): void
    {
        $this->teacher('old@example.test', 'Новиков', 'Петр');
        $linked = $this->teacher('linked@example.test', 'Новиков', 'Пётр', 55);

        $this->resolve($this->linkRequest(), ['teacherId' => $linked->getId()]);

        $this->assertRefused(409);
        self::assertSame(55, $this->column($linked, 'bilimtrack_user_id'));
        self::assertSame(1, $this->rows('bilimtrack_link_request'));
    }

    public function testResolveAcceptsOnlyACandidate(): void
    {
        $this->teacher('old@example.test', 'Новиков', 'Петр');
        $stranger = $this->teacher('else@example.test', 'Посторонний', 'Человек');
        $id = $this->linkRequest();

        foreach ([['teacherId' => $stranger->getId()], ['teacherId' => 999], ['teacherId' => 99999999999], ['teacherId' => (string) $stranger->getId()], [], null] as $body) {
            $this->resolve($id, $body);
            $this->assertRefused(422);
        }

        self::assertNull($this->column($stranger, 'bilimtrack_user_id'));
        self::assertSame(1, $this->rows('bilimtrack_link_request'));
        self::assertSame(3, $this->rows('teacher'));
    }

    public function testRequestOfSomeoneLinkedMeanwhileIsDropped(): void
    {
        $candidate = $this->teacher('old@example.test', 'Новиков', 'Петр');
        $this->teacher('mine@example.test', 'Новиков', 'Пётр', 100);

        foreach ([$candidate->getId(), null] as $teacherId) {
            $this->resolve($this->linkRequest(), ['teacherId' => $teacherId]);
            $this->assertRefused(409);
            self::assertSame(0, $this->rows('bilimtrack_link_request'));
        }
        self::assertNull($this->column($candidate, 'bilimtrack_user_id'));
        self::assertSame(3, $this->rows('teacher'));
    }

    public function testAccountCreatedAtTheSameMomentIsNotReportedAsOurs(): void
    {
        $id = $this->linkRequest();
        $this->rivalInserts('rival@example.test', 100);

        $this->resolve($id, ['teacherId' => null]);

        $this->assertRefused(409);
        self::assertSame(0, $this->rows('bilimtrack_link_request'));
        self::assertSame(2, $this->rows('teacher'));
    }

    public function testEmailTakenAtTheSameMomentKeepsTheRequest(): void
    {
        $id = $this->linkRequest();
        $this->rivalInserts('new@example.test', null);

        $this->resolve($id, ['teacherId' => null]);

        $this->assertRefused(409);
        self::assertSame(1, $this->rows('bilimtrack_link_request'));
    }

    // --- Helpers ---

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function roles(array $changes = []): array
    {
        return $changes + ['isSuperAdmin' => false, 'adminOrganizationIds' => [], 'directorInstituteIds' => [], 'expert' => null];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function save(Teacher $teacher, array $body, ?Organization $actingFor = null): array
    {
        $this->request('PUT', '/api/admin/users/'.$teacher->getId().'/roles', $body, null, $actingFor);
        self::assertResponseIsSuccessful();

        return $this->answer();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function refuse(Teacher $teacher, ?array $body, int $status): void
    {
        $this->request('PUT', '/api/admin/users/'.$teacher->getId().'/roles', $body);
        $this->assertRefused($status);
    }

    private function assertRefused(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertMatchesRegularExpression('/[а-я]/u', $this->answer()['error']);
    }

    private function assertNothingSaved(Teacher $teacher): void
    {
        self::assertSame(['ROLE_TEACHER'], $this->storedRoles($teacher));
        foreach (['organization_admin', 'director', 'expert'] as $table) {
            self::assertSame(0, $this->rows($table), $table);
        }
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function resolve(int $id, ?array $body): void
    {
        $this->request('POST', "/api/admin/link-requests/$id/resolve", $body);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    private function users(array $query = [], ?Organization $actingFor = null): array
    {
        $this->request('GET', '/api/admin/users?'.http_build_query($query), null, null, $actingFor);
        self::assertResponseIsSuccessful();

        return $this->answer();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[]
     */
    private function found(array $query): array
    {
        $list = $this->users($query);
        self::assertSame(count($list['items']), $list['total']);

        return array_column($list['items'], 'email');
    }

    /** How many queries the last request made. */
    private function queries(): int
    {
        return count(static::getContainer()->get('doctrine.debug_data_holder')->getData()['default'] ?? []);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(string $method, string $path, ?array $body = null, ?Teacher $as = null, ?Organization $actingFor = null): void
    {
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.static::getContainer()->get(JWTTokenManagerInterface::class)->create($as ?? $this->super),
        ];
        if (null !== $actingFor) {
            $headers['HTTP_X_ORGANIZATION_ID'] = (string) $actingFor->getId();
        }

        // The first request would otherwise reuse the entities built above.
        static::getContainer()->get('doctrine.debug_data_holder')->reset();
        static::getContainer()->get('doctrine')->getManager()->clear();
        $this->client->request($method, $path, [], [], $headers, null === $body ? null : json_encode($body));
    }

    /**
     * @return array<mixed>
     */
    private function answer(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * Read past the entity, so that a JSON object instead of a list shows up.
     *
     * @return string[]
     */
    private function storedRoles(Teacher $teacher): array
    {
        $json = $this->column($teacher, 'roles');
        self::assertStringStartsWith('[', $json);

        return json_decode($json, true);
    }

    private function directorRow(Teacher $teacher, Institute $institute): void
    {
        $this->db->insert('director', ['teacher_id' => $teacher->getId(), 'institute_id' => $institute->getId()]);
    }

    private function expert(Teacher $teacher, ?Organization $organization): Expert
    {
        $expert = (new Expert())->setTeacher($teacher)->setJobTitle('Эксперт')->setOrganization($organization);
        $teacher->addRole('ROLE_EXPERT');
        $this->em->persist($expert);
        $this->em->flush();

        return $expert;
    }

    private function answers(Teacher $teacher, int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->em->persist((new TeacherAnswer())->setTeacher($teacher)->setLink('https://example.test')->setActive(true)->setOrganization($this->muit));
        }
        $this->em->flush();
    }

    /** Пётр Новиков, Bilimtrack user 100. */
    private function linkRequest(): int
    {
        $repository = static::getContainer()->get(BilimtrackLinkRequestRepository::class);
        $repository->submit(new BilimtrackProfile(100, 'new@example.test', 'Новиков', 'Пётр', '', true, []));

        return (int) $this->db->fetchOne('SELECT id FROM bilimtrack_link_request WHERE bilimtrack_user_id = 100');
    }

    private function pendingRequestOf(int $bilimtrackId): void
    {
        static::getContainer()->get(BilimtrackLinkRequestRepository::class)
            ->submit(new BilimtrackProfile($bilimtrackId, '', 'Другой', 'Человек', '', true, []));
    }

    private function rivalInserts(string $email, ?int $bilimtrackId): void
    {
        $this->rival("INSERT INTO teacher (email, roles, bilimtrack_user_id) VALUES (?, '[\"ROLE_TEACHER\"]', ?)", [$email, $bilimtrackId]);
    }

    /**
     * Another request changes the data after the checks and before the write.
     *
     * @param array<int, mixed> $parameters
     */
    private function rival(string $sql, array $parameters): void
    {
        $rival = new class(DriverManager::getConnection($this->db->getParams()), $sql, $parameters) {
            /** @param array<int, mixed> $parameters */
            public function __construct(
                private readonly Connection $db,
                private readonly string     $sql,
                private readonly array      $parameters,
            )
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                $this->db->executeStatement($this->sql, $this->parameters);
                $this->db->close();
            }
        };
        $this->em->getEventManager()->addEventListener(Events::onFlush, $rival);
    }
}
