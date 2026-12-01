<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The teachers' questionnaire that existed before organizations were split
 * (stages, question titles and subtitles with no organization) and the years
 * it was answered against are handed to МУИТ instead of staying in the archive.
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

        // The questionnaire and the calendar.
        foreach (['stage', 'question_title', 'question_subtitle', 'years'] as $table) {
            $this->addSql(sprintf('UPDATE %s SET organization_id = %s WHERE organization_id IS NULL', $table, $muit));
        }

        $muitTeachers = sprintf('SELECT teacher_id FROM teacher_organization WHERE organization_id = %s', $muit);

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
               AND (
                 target_teacher_id IN (%2$s)
                 OR target_institute_id IN (SELECT id FROM institute WHERE organization_id = %1$s)
               )',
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
