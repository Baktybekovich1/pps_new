<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The teachers' questionnaire that existed before organizations were split
 * (stages, question titles and subtitles with no organization) and the years
 * it was answered against are handed to МУИТ instead of staying in the archive.
 * A year МУИТ already has under the same name is reused rather than duplicated.
 *
 * Answers, results and expert adjustments follow only when they belong to
 * МУИТ: the teacher works there, or the adjusted institute is theirs. Those of
 * teachers who work only in another organization stay in the archive — they
 * were given against a questionnaire that is МУИТ's now, so they must not
 * appear under МУИТ.
 */
final class Version20261201000000 extends AbstractMigration
{
    private const MUIT = "(SELECT id FROM organization WHERE name = 'МУИТ' ORDER BY id LIMIT 1)";

    public function getDescription(): string
    {
        return 'Assign the archived teacher questions and years, and the answers of МУИТ teachers, to the МУИТ organization.';
    }

    public function up(Schema $schema): void
    {
        $muit = self::MUIT;
        $muitTeachers = sprintf('SELECT teacher_id FROM teacher_organization WHERE organization_id = %s', $muit);

        // МУИТ may already run its own year under the same name as an archived
        // one. Handing it the archived year as well would leave it with two
        // current years of the same name, so what МУИТ recorded is moved onto
        // its own year instead and the archived one stays archived. This has
        // to run before the rows get an organization.
        $ownYear = static fn (string $oldYearId): string => sprintf(
            '(SELECT min(own.id) FROM years own JOIN years old ON old.id = %s
              WHERE old.organization_id IS NULL AND own.organization_id = %s AND own.name = old.name)',
            $oldYearId,
            $muit
        );

        $this->addSql(sprintf(
            'UPDATE teacher_answer SET academic_year_id = COALESCE(%s, academic_year_id)
             WHERE organization_id IS NULL AND teacher_id IN (%s)',
            $ownYear('teacher_answer.academic_year_id'),
            $muitTeachers
        ));
        $this->addSql(sprintf(
            'UPDATE results_of_year SET year_id = COALESCE(%s, year_id)
             WHERE organization_id IS NULL AND teacher_id IN (%s)',
            $ownYear('results_of_year.year_id'),
            $muitTeachers
        ));
        $this->addSql(sprintf(
            'UPDATE expert_adjustment SET academic_year_id = COALESCE(%1$s, academic_year_id)
             WHERE organization_id IS NULL
               AND (target_teacher_id IN (%2$s)
                    OR target_institute_id IN (SELECT id FROM institute WHERE organization_id = %3$s))',
            $ownYear('expert_adjustment.academic_year_id'),
            $muitTeachers,
            $muit
        ));

        // The questionnaire.
        foreach (['stage', 'question_title', 'question_subtitle'] as $table) {
            $this->addSql(sprintf('UPDATE %s SET organization_id = %s WHERE organization_id IS NULL', $table, $muit));
        }

        // The calendar: only years МУИТ does not already have under that name.
        $this->addSql(sprintf(
            'UPDATE years SET organization_id = %1$s
             WHERE organization_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM years own WHERE own.organization_id = %1$s AND own.name = years.name)',
            $muit
        ));

        // What МУИТ teachers recorded against it.
        foreach (['teacher_answer', 'results_of_year'] as $table) {
            $this->addSql(sprintf(
                'UPDATE %s SET organization_id = %s WHERE organization_id IS NULL AND teacher_id IN (%s)',
                $table,
                $muit,
                $muitTeachers
            ));
        }

        $this->addSql(sprintf(
            'UPDATE expert_adjustment SET organization_id = %1$s
             WHERE organization_id IS NULL
               AND (target_teacher_id IN (%2$s)
                    OR target_institute_id IN (SELECT id FROM institute WHERE organization_id = %1$s))',
            $muit,
            $muitTeachers
        ));
    }

    public function down(Schema $schema): void
    {
        // The rows that were archived cannot be told apart from the ones МУИТ
        // created itself afterwards, so this is deliberately not reversible.
        $this->throwIrreversibleMigrationException();
    }
}
