<?php

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Tells the schema tool about the doctrine-migrations bookkeeping table.
 *
 * The table has no entity, so doctrine:schema:validate would call the schema
 * out of sync and offer to drop it. Hiding it with `schema_filter` is not an
 * option: that also hides it from doctrine-migrations itself, which then
 * believes no migration was ever run and fails with "relation already exists"
 * on any database that already has the table.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class MigrationsTableSchemaListener
{
    private const TABLE = 'doctrine_migration_versions';

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();

        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('version', 'string', ['length' => 191]);
        $table->addColumn('executed_at', 'datetime', ['notnull' => false]);
        $table->addColumn('execution_time', 'integer', ['notnull' => false]);
        $table->setPrimaryKey(['version']);
    }
}
