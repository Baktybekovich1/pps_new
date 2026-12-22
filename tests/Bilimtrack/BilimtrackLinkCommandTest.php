<?php

namespace App\Tests\Bilimtrack;

use App\Entity\Institute;
use App\Entity\Teacher;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

class BilimtrackLinkCommandTest extends BilimtrackTestCase
{
    private Teacher $first;
    private Teacher $second;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = $this->teacher('first@example.test', 'Первый', 'Иван');
        $this->second = $this->teacher('second@example.test', 'Второй', 'Иван');
        $this->em->flush();
        $this->db->executeStatement('UPDATE institute SET bilimtrack_unit_id = NULL');
        $this->em->clear();
        $this->file = tempnam(sys_get_temp_dir(), 'links');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    public function testLinkCommandLinksEverythingAndMayBeRepeated(): void
    {
        $this->pendingRequest(501);
        $this->pendingRequest(777);
        $links = [
            'organizations' => ['18' => $this->comtehno->getId(), '20' => $this->unmapped->getId()],
            'institutes' => ['82' => $this->muitUnit->getId()],
            'teachers' => ['501' => $this->first->getId(), '502' => $this->second->getId()],
        ];

        $tester = $this->link($links);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('organizations: 1 new, 1 already linked', $tester->getDisplay());
        self::assertStringContainsString('institutes: 1 new, 0 already linked', $tester->getDisplay());
        self::assertStringContainsString('teachers: 2 new, 0 already linked', $tester->getDisplay());
        self::assertSame(501, $this->column($this->first, 'bilimtrack_user_id'));
        self::assertSame(502, $this->column($this->second, 'bilimtrack_user_id'));
        self::assertSame(82, $this->db->fetchOne('SELECT bilimtrack_unit_id FROM institute WHERE id = ?', [$this->muitUnit->getId()]));
        self::assertSame(20, $this->db->fetchOne('SELECT bilimtrack_id FROM organization WHERE id = ?', [$this->unmapped->getId()]));
        self::assertSame([777], $this->db->fetchFirstColumn('SELECT bilimtrack_user_id FROM bilimtrack_link_request'));

        $before = $this->state();
        $this->em->clear();
        $again = $this->link($links);
        $again->assertCommandIsSuccessful();
        self::assertStringContainsString('teachers: 0 new, 2 already linked', $again->getDisplay());
        self::assertSame($before, $this->state());
    }

    public function testLinkCommandDryRunChangesNothing(): void
    {
        $this->pendingRequest(501);
        $before = $this->state();

        $tester = $this->link([
            'institutes' => ['82' => $this->muitUnit->getId()],
            'teachers' => ['501' => $this->first->getId()],
        ], ['--dry-run' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('teachers: 1 new, 0 already linked', $tester->getDisplay());
        self::assertSame($before, $this->state());
    }

    public function testLinkCommandRefusesUnknownOrTakenTeacher(): void
    {
        $this->teacher('third@example.test', 'Третий', 'Иван', 503);
        $second = $this->second->getId();
        $this->db->executeStatement('UPDATE teacher SET bilimtrack_user_id = 502 WHERE id = ?', [$second]);
        $this->em->clear();
        $before = $this->state();
        $good = ['501' => $this->first->getId()];

        $refused = [
            'unknown teacher' => ['teachers' => $good + ['504' => 9999]],
            'teacher linked to someone else' => ['teachers' => $good + ['504' => $second]],
            'user linked to another teacher' => ['teachers' => ['503' => $this->first->getId()]],
            'one teacher twice' => ['teachers' => $good + ['504' => $this->first->getId()]],
            'unknown institute' => ['teachers' => $good, 'institutes' => ['82' => 9999]],
            'unknown organization' => ['teachers' => $good, 'organizations' => ['20' => 9999]],
            'organization linked to another id' => ['teachers' => $good, 'organizations' => ['20' => $this->muit->getId()]],
            'not an id' => ['teachers' => $good + ['abc' => $second]],
            'value is not an id' => ['teachers' => ['501' => (string) $this->first->getId()]],
            'unknown section' => ['teachers' => $good, 'teacher' => []],
            'section is not a map' => ['teachers' => 5],
        ];
        foreach ($refused as $case => $links) {
            $this->em->clear();
            self::assertSame(1, $this->link($links)->getStatusCode(), $case);
            self::assertSame($before, $this->state(), $case);
        }
    }

    public function testLinkMovesFromAnEmptyAccountOnlyWhenAsked(): void
    {
        $empty = $this->teacher('empty@example.test', 'Первый', 'Иван', 501);
        $empty->setBilimtrackWorkplaces([['organizationId' => 19, 'academicUnitId' => 82]]);
        $this->workplace($empty, $this->em->find(Institute::class, $this->muitUnit->getId()));
        $this->em->clear();
        $before = $this->state();
        $links = ['teachers' => ['501' => $this->first->getId(), '502' => $this->second->getId()]];
        $move = sprintf('501: account %d → account %d', $empty->getId(), $this->first->getId());

        self::assertSame(1, $this->link($links)->getStatusCode());
        self::assertSame($before, $this->state());

        $this->em->clear();
        $dryRun = $this->link($links, ['--replace-empty' => true, '--dry-run' => true]);
        $dryRun->assertCommandIsSuccessful();
        self::assertStringContainsString($move, $dryRun->getDisplay());
        self::assertSame($before, $this->state());

        $this->em->clear();
        $tester = $this->link($links, ['--replace-empty' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($move, $tester->getDisplay());
        self::assertStringContainsString('teachers: 1 new, 0 already linked, 1 moved', $tester->getDisplay());
        self::assertSame(501, $this->column($this->first, 'bilimtrack_user_id'));
        self::assertSame(502, $this->column($this->second, 'bilimtrack_user_id'));
        self::assertStringContainsString(sprintf('%d Иван Первый', $empty->getId()), $tester->getDisplay());
        self::assertStringNotContainsString(sprintf('%d Иван Первый', $empty->getId()), $dryRun->getDisplay());
        self::assertNull($this->column($empty, 'bilimtrack_user_id'));
        self::assertNull($this->column($empty, 'bilimtrack_workplaces'));
        self::assertSame(1, $this->rows('teacher_organization'));

        $this->em->clear();
        $this->link($links, ['--replace-empty' => true])->assertCommandIsSuccessful();
    }

    /**
     * @dataProvider belongings
     */
    public function testLinkNeverMovesFromAnAccountInUse(string $sql): void
    {
        $holder = $this->teacher('holder@example.test', 'Первый', 'Иван', 501);
        $this->db->executeStatement("INSERT INTO years (name, is_current, is_locked, organization_id) VALUES ('2026', true, false, 2)");
        $this->db->executeStatement(str_replace(':holder', (string) $holder->getId(), $sql));
        $this->em->clear();
        $before = $this->state();

        $tester = $this->link(
            ['teachers' => ['502' => $this->second->getId(), '501' => $this->first->getId()]],
            ['--replace-empty' => true]
        );

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(sprintf('account %d', $holder->getId()), $tester->getDisplay());
        self::assertStringContainsString('501', $tester->getDisplay());
        self::assertSame($before, $this->state());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function belongings(): iterable
    {
        yield 'an answer' => ['INSERT INTO teacher_answer (teacher_id, active) VALUES (:holder, false)'];
        yield 'results' => ['INSERT INTO results_of_year (teacher_id, year_id) VALUES (:holder, 1)'];
        yield 'a director' => ['INSERT INTO director (teacher_id, institute_id) VALUES (:holder, 1)'];
        yield 'an expert' => ["INSERT INTO expert (teacher_id, job_title) VALUES (:holder, 'x')"];
        yield 'an adjustment' => ["WITH e AS (INSERT INTO expert (job_title) VALUES ('x') RETURNING id)
            INSERT INTO expert_adjustment (expert_id, target_teacher_id, points, reason, is_active, created_at)
            SELECT id, :holder, 1, 'x', true, now() FROM e"];
        yield 'an admin' => ['INSERT INTO organization_admin (teacher_id, organization_id) VALUES (:holder, 1)'];
        yield 'a super admin' => ["UPDATE teacher SET roles = '[\"ROLE_TEACHER\",\"ROLE_SUPER_ADMIN\"]' WHERE id = :holder"];
    }

    /**
     * @dataProvider changesAfterTheCheck
     */
    public function testLinkMadeAfterTheCheckIsNotOverwritten(string $sql): void
    {
        $empty = $this->teacher('empty@example.test', 'Первый', 'Иван', 501);
        $this->linkFirstTo(400);
        file_put_contents($this->file, json_encode([
            'organizations' => ['20' => $this->unmapped->getId()],
            'institutes' => ['82' => $this->muitUnit->getId()],
            'teachers' => ['501' => $this->first->getId(), '502' => $this->second->getId()],
        ]));

        // The counts are printed between the check and the writing.
        $output = new class(fn () => $this->db->executeStatement($sql)) extends BufferedOutput {
            private bool $done = false;

            public function __construct(private readonly \Closure $approve)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);
                if (!$this->done && str_contains($message, 'teachers:')) {
                    $this->done = true;
                    ($this->approve)();
                }
            }
        };
        $expected = null;
        try {
            (new Application(static::$kernel))->find('app:bilimtrack:link')
                ->run(new ArrayInput(['file' => $this->file, '--replace-empty' => true, '--relink' => true]), $output);
        } catch (\RuntimeException $e) {
            $expected = $e->getMessage();
        }

        self::assertStringContainsString('Nothing was changed', (string) $expected);
        $after = $this->state();
        $this->db->executeStatement('UPDATE teacher SET bilimtrack_user_id = NULL');
        $this->db->executeStatement('UPDATE teacher SET bilimtrack_user_id = 501 WHERE id = ?', [$empty->getId()]);
        $this->linkFirstTo(400);
        $this->db->executeStatement('UPDATE organization SET bilimtrack_id = NULL WHERE id = ?', [$this->unmapped->getId()]);
        $this->db->executeStatement('UPDATE institute SET bilimtrack_unit_id = NULL');
        $this->db->executeStatement($sql);
        self::assertSame($this->state(), $after, 'only the change made meanwhile is there');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changesAfterTheCheck(): iterable
    {
        yield 'the account got another person' => ["UPDATE teacher SET bilimtrack_user_id = 600 WHERE email = 'second@example.test'"];
        yield 'the relinked account got yet another person' => ["UPDATE teacher SET bilimtrack_user_id = 600 WHERE email = 'first@example.test'"];
        yield 'the organization got another id' => ["UPDATE organization SET bilimtrack_id = 30 WHERE name = 'Другая'"];
        yield 'the institute got another id' => ["UPDATE institute SET bilimtrack_unit_id = 90 WHERE name = 'Институт'"];
        yield 'the empty account got another person' => ["UPDATE teacher SET bilimtrack_user_id = 600 WHERE email = 'empty@example.test'"];
    }

    public function testReplaceEmptyDoesNotRelinkTheChosenAccount(): void
    {
        $this->teacher('empty@example.test', 'Первый', 'Иван', 501);
        $this->db->executeStatement('UPDATE teacher SET bilimtrack_user_id = 600 WHERE id = ?', [$this->first->getId()]);
        $this->em->clear();
        $before = $this->state();

        self::assertSame(1, $this->link(['teachers' => ['501' => $this->first->getId()]], ['--replace-empty' => true])->getStatusCode());
        self::assertSame($before, $this->state());
    }

    public function testRelinkMovesTheTeacherToTheMergedAccount(): void
    {
        $this->linkFirstTo(400);
        $this->pendingRequest(501);
        $before = $this->state();
        $links = ['teachers' => ['501' => $this->first->getId(), '502' => $this->second->getId()]];
        $move = sprintf('account %d Иван Первый', $this->first->getId());

        self::assertSame(1, $this->link($links)->getStatusCode());
        self::assertSame($before, $this->state());

        $this->em->clear();
        $dryRun = $this->link($links, ['--relink' => true, '--dry-run' => true]);
        $dryRun->assertCommandIsSuccessful();
        self::assertStringContainsString($move, $dryRun->getDisplay());
        self::assertStringContainsString('400 → 501', $dryRun->getDisplay());
        self::assertSame($before, $this->state());

        $this->em->clear();
        $tester = $this->link($links, ['--relink' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString($move, $tester->getDisplay());
        self::assertStringContainsString('400 → 501', $tester->getDisplay());
        self::assertStringContainsString('teachers: 1 new, 0 already linked, 1 relinked', $tester->getDisplay());
        self::assertSame(501, $this->column($this->first, 'bilimtrack_user_id'));
        self::assertSame(502, $this->column($this->second, 'bilimtrack_user_id'));
        self::assertSame(0, $this->rows('bilimtrack_link_request'));

        $this->em->clear();
        $again = $this->link($links, ['--relink' => true]);
        $again->assertCommandIsSuccessful();
        self::assertStringContainsString('teachers: 0 new, 2 already linked', $again->getDisplay());
    }

    public function testRelinkTakesTheIdFromAnEmptyAccountOnlyTogetherWithReplaceEmpty(): void
    {
        $this->linkFirstTo(400);
        $empty = $this->teacher('empty@example.test', 'Первый', 'Иван', 501);
        $this->em->clear();
        $before = $this->state();
        $links = ['teachers' => ['501' => $this->first->getId()]];

        foreach ([['--relink' => true], ['--replace-empty' => true]] as $options) {
            $this->em->clear();
            self::assertSame(1, $this->link($links, $options)->getStatusCode());
            self::assertSame($before, $this->state());
        }

        $this->em->clear();
        $tester = $this->link($links, ['--relink' => true, '--replace-empty' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('teachers: 0 new, 0 already linked, 1 moved, 1 relinked', $tester->getDisplay());
        self::assertSame(501, $this->column($this->first, 'bilimtrack_user_id'));
        self::assertNull($this->column($empty, 'bilimtrack_user_id'));
    }

    public function testRelinkRefusesWhatItMustNotTouch(): void
    {
        $this->linkFirstTo(400);
        $used = $this->teacher('used@example.test', 'Третий', 'Иван', 501);
        $this->db->executeStatement('INSERT INTO teacher_answer (teacher_id, active) VALUES (?, true)', [$used->getId()]);
        $empty = $this->teacher('empty@example.test', 'Четвёртый', 'Иван', 503);
        $this->db->executeStatement('UPDATE institute SET bilimtrack_unit_id = 82 WHERE id = ?', [$this->muitUnit->getId()]);
        $this->em->clear();
        $before = $this->state();

        $refused = [
            'an account in use holds the id' => ['teachers' => ['501' => $this->first->getId()]],
            'the empty holder is in the file itself' => ['teachers' => ['503' => $this->first->getId(), '504' => $empty->getId()]],
            'one bad line stops the rest' => ['teachers' => ['505' => $this->first->getId(), '506' => 9999]],
            'organizations' => ['organizations' => ['20' => $this->muit->getId()]],
            'institutes' => ['institutes' => ['83' => $this->muitUnit->getId()]],
        ];
        foreach ($refused as $case => $links) {
            $this->em->clear();
            self::assertSame(1, $this->link($links, ['--relink' => true, '--replace-empty' => true])->getStatusCode(), $case);
            self::assertSame($before, $this->state(), $case);
        }
    }

    private function linkFirstTo(int $bilimtrackId): void
    {
        $this->db->executeStatement('UPDATE teacher SET bilimtrack_user_id = ? WHERE id = ?', [$bilimtrackId, $this->first->getId()]);
        $this->em->clear();
    }

    public function testEveryBilimtrackOrganizationHasToBeLinked(): void
    {
        // 18 and 19 are linked in setUp, 20 is not.
        $before = $this->state();
        $tester = $this->link(['organizations' => ['18' => $this->comtehno->getId()], 'teachers' => ['501' => $this->first->getId()]]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('organization 20 (КИТЭ) is not linked', $tester->getDisplay());
        self::assertSame($before, $this->state());

        $this->em->clear();
        $missing = $this->link(['organizations' => ['20' => 9999]]);
        self::assertStringContainsString('there is no such record', $missing->getDisplay());

        $this->em->clear();
        $this->link(['organizations' => [], 'teachers' => ['501' => $this->first->getId()]])->assertCommandIsSuccessful();
    }

    public function testLinkCommandRefusesAnUnreadableFile(): void
    {
        file_put_contents($this->file, '{broken');

        self::assertSame(1, $this->execute([])->getStatusCode());
    }

    /**
     * @param array<string, mixed> $links
     * @param array<string, mixed> $options
     */
    private function link(array $links, array $options = []): CommandTester
    {
        file_put_contents($this->file, json_encode($links));

        return $this->execute($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function execute(array $options): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:bilimtrack:link'));
        $tester->execute(['file' => $this->file] + $options);

        return $tester;
    }

    /**
     * @return array<int, mixed>
     */
    private function state(): array
    {
        return [
            $this->db->fetchAllKeyValue('SELECT id, bilimtrack_user_id FROM teacher ORDER BY id'),
            $this->db->fetchAllKeyValue('SELECT id, bilimtrack_id FROM organization ORDER BY id'),
            $this->db->fetchAllKeyValue('SELECT id, bilimtrack_unit_id FROM institute ORDER BY id'),
            $this->db->fetchFirstColumn('SELECT bilimtrack_user_id FROM bilimtrack_link_request ORDER BY id'),
        ];
    }
}
