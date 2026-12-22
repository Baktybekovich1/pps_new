<?php

namespace App\Tests\Bilimtrack;

use App\Entity\Teacher;
use Symfony\Bundle\FrameworkBundle\Console\Application;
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
