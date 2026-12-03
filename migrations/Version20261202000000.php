<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Positions become per organization and move from the person to the workplace.
 * Every organization gets its own copy of the positions its teachers hold, so
 * nobody has to choose again.
 *
 * teacher.position_id and the old shared positions (organization IS NULL) are
 * left in place, unmapped, so that the step can be rolled back without loss.
 *
 * Organizations get a type; МУИТ is the university, the rest are colleges.
 */
final class Version20261202000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Per-organization positions held per workplace, and organization types.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE organization ADD type VARCHAR(20) DEFAULT 'college' NOT NULL");
        $this->addSql("UPDATE organization SET type = 'university' WHERE name = 'МУИТ'");

        $this->addSql('ALTER TABLE position ADD organization_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE position ADD CONSTRAINT FK_462CE4F532C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_462CE4F532C8A3DE ON position (organization_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_POSITION_ORG_NAME ON position (organization_id, name)');

        $this->addSql('ALTER TABLE teacher_organization ADD position_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE teacher_organization ADD CONSTRAINT FK_5731974EDD842E46 FOREIGN KEY (position_id) REFERENCES position (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_5731974EDD842E46 ON teacher_organization (position_id)');

        $this->addSql(
            'INSERT INTO position (name, reduction, organization_id)
             SELECT DISTINCT ON (w.organization_id, p.name) p.name, p.reduction, w.organization_id
             FROM teacher_organization w
             JOIN teacher t ON t.id = w.teacher_id
             JOIN position p ON p.id = t.position_id
             ORDER BY w.organization_id, p.name, p.id'
        );
        $this->addSql(
            'UPDATE teacher_organization w SET position_id = own.id
             FROM teacher t, position shared, position own
             WHERE t.id = w.teacher_id AND shared.id = t.position_id
               AND own.organization_id = w.organization_id AND own.name = shared.name'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE teacher_organization DROP CONSTRAINT FK_5731974EDD842E46');
        $this->addSql('DROP INDEX IDX_5731974EDD842E46');
        $this->addSql('ALTER TABLE teacher_organization DROP position_id');
        $this->addSql('DELETE FROM position WHERE organization_id IS NOT NULL');
        $this->addSql('ALTER TABLE position DROP CONSTRAINT FK_462CE4F532C8A3DE');
        $this->addSql('DROP INDEX IDX_462CE4F532C8A3DE');
        $this->addSql('DROP INDEX UNIQ_POSITION_ORG_NAME');
        $this->addSql('ALTER TABLE position DROP organization_id');
        $this->addSql('ALTER TABLE organization DROP type');
    }
}
