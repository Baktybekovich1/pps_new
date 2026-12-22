<?php

namespace App\Tests\Bilimtrack;

use App\Entity\QuestionSubtitle;
use App\Entity\QuestionTitle;
use App\Entity\Stage;
use App\Entity\Teacher;
use App\Entity\TeacherAnswer;
use App\Service\Bilimtrack\NameKey;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class BilimtrackLoginTest extends BilimtrackTestCase
{
    /** As Bilimtrack makes them: 32 random bytes in base64url. */
    private const CODE = 'Ab3-_xYz0123456789Ab3-_xYz0123456789Ab3-_xY';

    /** @var array<int, array{method: string, url: string, options: array<string, mixed>}> */
    private array $calls = [];
    /** @var \Closure(): MockResponse */
    private \Closure $bilimtrack;

    protected function setUp(): void
    {
        parent::setUp();

        static::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) {
            $this->calls[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return ($this->bilimtrack)();
        }));
    }

    protected function tearDown(): void
    {
        $_ENV['BILIMTRACK_SSO_SECRET'] = $_SERVER['BILIMTRACK_SSO_SECRET'] = 'test-sso-secret';
        parent::tearDown();
    }

    public function testLinkedTeacherSignsInAndKeepsAnswers(): void
    {
        $teacher = $this->teacher('old@example.test', 'Иванов', 'Иван', 7);
        $stage = (new Stage())->setName('Этап')->setActive(true);
        $stage->setOrganization($this->muit);
        $title = (new QuestionTitle())->setName('Раздел')->setStage($stage);
        $title->setOrganization($this->muit);
        $question = (new QuestionSubtitle())->setName('Награда')->setTitle($title)->setPoint(5);
        $question->setOrganization($this->muit);
        $answer = (new TeacherAnswer())->setTeacher($teacher)->setSubtitle($question)->setActive(true);
        $answer->setOrganization($this->muit);
        foreach ([$stage, $title, $question, $answer] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->login(['userId' => 7, 'email' => 'new@example.test', 'lastName' => 'Иванов', 'firstName' => 'Иван']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($teacher->getId(), $this->signedInId());
        self::assertSame(1, $this->rows('teacher'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM teacher_answer WHERE teacher_id = ?', [$teacher->getId()]));
        self::assertSame('old@example.test', $this->column($teacher, 'email'));
    }

    public function testCodeIsExchangedServerToServerWithTheSecret(): void
    {
        $this->teacher('old@example.test', 'Иванов', 'Иван', 7);
        $this->login(['userId' => 7]);

        self::assertCount(1, $this->calls);
        self::assertSame('POST', $this->calls[0]['method']);
        self::assertSame('https://api.bilimtrack.com/api/v1/auth/pps/exchange/', $this->calls[0]['url']);
        self::assertSame(json_encode(['code' => self::CODE]), $this->calls[0]['options']['body']);
        self::assertContains('Authorization: Bearer test-sso-secret', $this->calls[0]['options']['headers']);
        // Bilimtrack's proxy writes unknown headers to its log.
        self::assertStringNotContainsStringIgnoringCase('X-PPS', implode("\n", $this->calls[0]['options']['headers']));
        // A redirect would carry the secret to another host.
        self::assertSame(0, $this->calls[0]['options']['max_redirects']);
        self::assertEquals(5, $this->calls[0]['options']['timeout']);
        self::assertEquals(5, $this->calls[0]['options']['max_duration']);
    }

    public function testNamesAreRefreshedButBlankDoesNotErase(): void
    {
        $teacher = $this->teacher('old@example.test', 'Прежняя', 'Анна', 7);

        $this->login(['userId' => 7, 'lastName' => ' Новая ', 'firstName' => 'Анна', 'middleName' => ' ']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Новая', $this->column($teacher, 'last_name'));
        self::assertSame('Анна', $this->column($teacher, 'first_name'));
        self::assertSame('Прежнее', $this->column($teacher, 'middle_name'));
    }

    public function testUnlinkedNonTeacherIsRefused(): void
    {
        $this->login(['isTeacher' => false]);

        $this->assertRefused(403, 'not_teacher');
        self::assertSame(0, $this->rows('teacher'));
        self::assertSame(0, $this->rows('bilimtrack_link_request'));
    }

    public function testLinkedNonTeacherSignsIn(): void
    {
        $teacher = $this->teacher('old@example.test', 'Иванов', 'Иван', 7);

        $this->login(['userId' => 7, 'isTeacher' => false]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($teacher->getId(), $this->signedInId());
    }

    public function testNewTeacherIsCreatedWithPendingWorkplaces(): void
    {
        $this->login(['workplaces' => [
            ['organizationId' => 19, 'academicUnitId' => 82],
            ['organizationId' => 777, 'academicUnitId' => 82],
        ]]);

        self::assertResponseStatusCodeSame(200);
        $me = $this->me();
        self::assertTrue($me['linked']);
        self::assertSame('Новиков', $me['lastName']);
        self::assertSame([], $me['teacherOrganizations']);
        self::assertSame(
            [['organizationId' => $this->muit->getId(), 'instituteId' => $this->muitUnit->getId()]],
            $me['pendingWorkplaces']
        );
        $row = $this->db->fetchAssociative('SELECT email, roles, bilimtrack_user_id FROM teacher');
        self::assertSame(['new@example.test', '["ROLE_TEACHER"]', 100], array_values($row));
    }

    public function testPendingWorkplacesAreOnlyTheMissingOnes(): void
    {
        $teacher = $this->teacher('old@example.test', 'Иванов', 'Иван', 7);
        $this->workplace($teacher, $this->muitUnit);

        $this->login(['userId' => 7, 'workplaces' => [
            ['organizationId' => 19, 'academicUnitId' => 82],
            // The unit belongs to another organization, so it is not offered.
            ['organizationId' => 18, 'academicUnitId' => 82],
            ['organizationId' => 18, 'academicUnitId' => null],
        ]]);

        self::assertSame(
            [['organizationId' => $this->comtehno->getId(), 'instituteId' => null]],
            $this->me()['pendingWorkplaces']
        );
    }

    public function testKnownUnitWinsAmongWorkplacesOfOneOrganization(): void
    {
        $this->login(['workplaces' => [
            ['organizationId' => 18, 'academicUnitId' => 999],
            ['organizationId' => 18, 'academicUnitId' => 41],
        ]]);

        self::assertSame(
            [['organizationId' => $this->comtehno->getId(), 'instituteId' => $this->comtehnoUnit->getId()]],
            $this->me()['pendingWorkplaces']
        );
    }

    public function testTeacherWithoutEmailIsCreated(): void
    {
        $this->login(['userId' => 55, 'email' => ' ']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('bilimtrack-55@users.invalid', $this->db->fetchOne('SELECT email FROM teacher'));
    }

    public function testEmailOfAnotherLinkedTeacherIsNotReused(): void
    {
        $other = $this->teacher('Shared@example.test', 'Иванов', 'Иван', 7);

        $this->login(['userId' => 55, 'email' => 'shared@example.test']);

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($other->getId(), $this->signedInId());
        self::assertSame(
            'bilimtrack-55@users.invalid',
            $this->db->fetchOne('SELECT email FROM teacher WHERE bilimtrack_user_id = 55')
        );
    }

    public function testSimilarNameGoesToReview(): void
    {
        $this->teacher('old@example.test', 'елкина', 'гулнара');

        $this->login(['lastName' => 'Ёлкина', 'firstName' => 'Гүлнара']);

        $this->assertRefused(409, 'link_review');
        self::assertSame(1, $this->rows('teacher'));
        self::assertSame(1, $this->rows('bilimtrack_link_request'));
        $request = $this->db->fetchAssociative('SELECT * FROM bilimtrack_link_request');
        self::assertSame(100, $request['bilimtrack_user_id']);
        self::assertSame('Ёлкина Гүлнара', $request['full_name']);
        self::assertSame('new@example.test', $request['email']);
        self::assertSame(100, json_decode($request['profile'], true)['userId']);
    }

    public function testSwappedNamesGoToReview(): void
    {
        $this->teacher('old@example.test', 'Гулнара', 'Елкина');

        $this->login(['lastName' => 'Елкина', 'firstName' => 'Гулнара']);

        $this->assertRefused(409, 'link_review');
    }

    public function testMisspelledAccountGoesToReviewInsteadOfAnEmptyOne(): void
    {
        $this->teacher('old@example.test', 'Issamatova', 'Gulzina');

        $this->login(['lastName' => 'Исаматова', 'firstName' => 'Гульзинат']);

        $this->assertRefused(409, 'link_review');
        self::assertSame(1, $this->rows('teacher'));
    }

    public function testTooLongNamesAndEmailDoNotBreakTheLogin(): void
    {
        $long = ['email' => str_repeat('a', 300).'@example.test', 'lastName' => str_repeat('Ж', 300), 'middleName' => str_repeat('о', 300)];

        $this->login($long);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['bilimtrack-100@users.invalid', 255, 255],
            $this->db->fetchNumeric('SELECT email, length(last_name), length(middle_name) FROM teacher')
        );

        $this->teacher('old@example.test', 'Калматова', 'Айгерим');
        $this->login(['userId' => 101, 'lastName' => 'Калматова'] + $long);
        $this->assertRefused(409, 'link_review');
    }

    public function testSimilarNameOfALinkedTeacherDoesNotBlock(): void
    {
        $this->teacher('old@example.test', 'Новиков', 'Пётр', 7);

        $this->login([]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $this->rows('teacher'));
    }

    public function testSameEmailGoesToReview(): void
    {
        $teacher = $this->teacher('Owner@Example.test', 'Совсем', 'Другой');

        $this->login(['email' => 'owner@example.TEST']);

        $this->assertRefused(409, 'link_review');
        self::assertNull($this->column($teacher, 'bilimtrack_user_id'));
        self::assertSame(1, $this->rows('teacher'));
    }

    public function testRepeatedReviewKeepsOneRequest(): void
    {
        $this->teacher('old@example.test', 'Новиков', 'Пётр');

        $this->login([]);
        $this->login(['email' => 'changed@example.test']);

        $this->assertRefused(409, 'link_review');
        self::assertSame(
            ['changed@example.test'],
            $this->db->fetchFirstColumn('SELECT email FROM bilimtrack_link_request')
        );
    }

    public function testInvalidCodeIsRefused(): void
    {
        $this->bilimtrack = static fn () => new MockResponse('{"code":"invalid"}', ['http_code' => 400]);
        $this->post(['code' => self::CODE]);
        $this->assertRefused(401, 'code_invalid');

        $this->calls = [];
        $wrong = [
            null,
            [],
            ['code' => ' '],
            ['code' => ['x']],
            ['code' => substr(self::CODE, 1)],
            ['code' => self::CODE.'A'],
            ['code' => self::CODE."\n"],
            ['code' => substr(self::CODE, 1).'+'],
            ['code' => substr(self::CODE, 1).'я'],
        ];
        foreach ($wrong as $body) {
            $this->post($body);
            $this->assertRefused(401, 'code_invalid');
        }
        self::assertSame([], $this->calls);
    }

    public function testUnavailableBilimtrackGives503(): void
    {
        $answers = [
            'timeout' => static fn () => throw new TimeoutException('Idle timeout'),
            'error' => static fn () => new MockResponse('oops', ['http_code' => 500]),
            'unauthorized' => static fn () => new MockResponse('{}', ['http_code' => 401]),
            'wrong secret' => static fn () => new MockResponse('{}', ['http_code' => 403]),
            'redirect' => static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://elsewhere.test/']]),
            'not json' => static fn () => new MockResponse('<html>'),
            'no profile' => static fn () => new MockResponse('{"data":null}'),
            'no user id' => static fn () => new MockResponse('{"data":{"isTeacher":true}}'),
        ];
        foreach ($answers as $case => $answer) {
            $this->bilimtrack = $answer;
            $this->post(['code' => self::CODE]);
            self::assertSame(503, $this->client->getResponse()->getStatusCode(), $case);
            $this->assertRefused(503, 'bilimtrack_unavailable');
        }
        self::assertSame(0, $this->rows('teacher'));
    }

    public function testEmptySecretSwitchesTheLoginOff(): void
    {
        $_ENV['BILIMTRACK_SSO_SECRET'] = $_SERVER['BILIMTRACK_SSO_SECRET'] = '';

        $this->login([]);

        $this->assertRefused(503, 'bilimtrack_unavailable');
        self::assertSame([], $this->calls);
    }

    public function testTokenLivesTwelveHours(): void
    {
        $this->login([]);

        $payload = static::getContainer()->get(JWTEncoderInterface::class)->decode($this->token());
        self::assertSame(43200, $payload['exp'] - $payload['iat']);
    }

    public function testExpiredTokenInTheHeaderDoesNotGetInTheWay(): void
    {
        $this->bilimtrack = fn () => $this->profile([]);
        $this->client->request('POST', '/api/auth/bilimtrack', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer stale',
        ], json_encode(['code' => self::CODE]));

        self::assertResponseStatusCodeSame(200);
    }

    public function testSimultaneousFirstLoginsShareOneAccount(): void
    {
        $this->rivalInserts('new@example.test', 100);

        $this->login([]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->rows('teacher'));
        self::assertSame($this->db->fetchOne('SELECT id FROM teacher'), $this->signedInId());
    }

    public function testEmailTakenMeanwhileDoesNotOpenThatAccount(): void
    {
        $this->rivalInserts('new@example.test', null);

        $this->login([]);

        $this->assertRefused(503, 'bilimtrack_unavailable');
        self::assertSame(1, $this->rows('teacher'));
        self::assertNull($this->db->fetchOne('SELECT bilimtrack_user_id FROM teacher'));
    }

    public function testCreatedTeacherLeavesNoPendingRequest(): void
    {
        $this->pendingRequest(100);
        $this->pendingRequest(101);

        $this->login([]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([101], $this->db->fetchFirstColumn('SELECT bilimtrack_user_id FROM bilimtrack_link_request'));
    }

    public function testLinkedTeacherLeavesNoPendingRequest(): void
    {
        $this->teacher('mine@example.test', 'Новиков', 'Пётр', 100);
        $this->pendingRequest(100);
        $this->pendingRequest(101);

        $this->login([]);

        self::assertResponseIsSuccessful();
        self::assertSame([101], $this->db->fetchFirstColumn('SELECT bilimtrack_user_id FROM bilimtrack_link_request'));
    }

    public function testLinkedTeacherCannotRenameThemselves(): void
    {
        $body = ['firstName' => 'Другой', 'lastName' => 'Человек', 'middleName' => 'X', 'workplaces' => [
            ['organizationId' => $this->muit->getId(), 'instituteId' => $this->muitUnit->getId(), 'regular' => true, 'positionId' => null],
        ]];
        $teacher = $this->teacher('old@example.test', 'Иванов', 'Иван', 7);
        $this->login(['userId' => 7, 'lastName' => 'Иванов', 'firstName' => 'Иван']);

        $this->client->request('PUT', '/api/me/registration-step2', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token(),
        ], json_encode($body));

        self::assertResponseIsSuccessful();
        self::assertSame('Иванов', $this->column($teacher, 'last_name'));
        self::assertSame('Иван', $this->column($teacher, 'first_name'));
        self::assertSame('Прежнее', $this->column($teacher, 'middle_name'));
        self::assertSame(1, $this->rows('teacher_organization'));
    }

    public function testNameKeyIgnoresCaseSpacingAndKyrgyzLetters(): void
    {
        self::assertSame('оторбаев унсун', NameKey::of("  ӨТӨРБАЕВ\u{a0}", ' Үңсүн '));
    }

    /**
     * Another request creates an account after the checks and before the insert.
     */
    private function rivalInserts(string $email, ?int $bilimtrackId): void
    {
        $rival = new class(DriverManager::getConnection($this->db->getParams()), $email, $bilimtrackId) {
            public function __construct(
                private readonly Connection $db,
                private readonly string     $email,
                private readonly ?int       $bilimtrackId,
            )
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                $this->db->executeStatement(
                    "INSERT INTO teacher (email, roles, last_name, first_name, bilimtrack_user_id)
                     VALUES (?, '[\"ROLE_TEACHER\"]', 'Новиков', 'Пётр', ?)",
                    [$this->email, $this->bilimtrackId]
                );
                $this->db->close();
            }
        };
        $this->em->getEventManager()->addEventListener(Events::onFlush, $rival);
    }

    /**
     * @param array<string, mixed> $profile
     */
    private function login(array $profile): void
    {
        $this->bilimtrack = fn () => $this->profile($profile);
        $this->post(['code' => self::CODE]);
    }

    /**
     * @param array<string, mixed> $profile
     */
    private function profile(array $profile): MockResponse
    {
        return new MockResponse(json_encode(['data' => $profile + [
            'userId' => 100,
            'email' => 'new@example.test',
            'lastName' => 'Новиков',
            'firstName' => 'Пётр',
            'middleName' => '',
            'isTeacher' => true,
            'workplaces' => [],
        ]]));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function post(?array $body): void
    {
        $this->client->request('POST', '/api/auth/bilimtrack', [], [], ['CONTENT_TYPE' => 'application/json'], null === $body ? null : json_encode($body));
    }

    private function token(): string
    {
        return json_decode($this->client->getResponse()->getContent(), true)['token'];
    }

    private function signedInId(): int
    {
        $payload = static::getContainer()->get(JWTEncoderInterface::class)->decode($this->token());

        return $this->db->fetchOne('SELECT id FROM teacher WHERE email = ?', [$payload['username']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function me(): array
    {
        $this->client->request('GET', '/api/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token()]);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function assertRefused(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        $body = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame($code, $body['code']);
        self::assertMatchesRegularExpression('/[а-я]/u', $body['error']);
        self::assertArrayNotHasKey('token', $body);
    }
}
