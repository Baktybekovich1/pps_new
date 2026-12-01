<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The teachers' questionnaire that existed before organizations were split
 * (stages, question titles and subtitles with no organization), the years and
 * the answers, results and adjustments given against them are handed to МУИТ
 * instead of staying in the archive.
 */
final class Version20261201000000 extends AbstractMigration
{
    // Questions and the year calendar they were answered against, then
    // everything recorded on top of them.
    private const TABLES = [
        'stage',
        'question_title',
        'question_subtitle',
        'years',
        'teacher_answer',
        'results_of_year',
        'expert_adjustment',
    ];

    public function getDescription(): string
    {
        return 'Assign the archived teacher questions, years and their answers to the МУИТ organization.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(sprintf(
                "UPDATE %s SET organization_id = (SELECT id FROM organization WHERE name = 'МУИТ' ORDER BY id LIMIT 1) WHERE organization_id IS NULL",
                $table
            ));
        }
    }

    public function down(Schema $schema): void
    {
        // The rows that were archived cannot be told apart from the ones МУИТ
        // created itself afterwards, so this is deliberately not reversible.
        $this->throwIrreversibleMigrationException();
    }
}
