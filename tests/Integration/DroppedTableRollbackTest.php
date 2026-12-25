<?php

namespace Articulate\Tests\Integration;

use Articulate\Connection;
use Articulate\Modules\Database\SchemaComparator\DatabaseSchemaComparator;
use Articulate\Modules\Database\SchemaComparator\Models\TableCompareResult;
use Articulate\Modules\Database\SchemaReader\DatabaseColumn;
use Articulate\Modules\Database\SchemaReader\SchemaReaderFactory;
use Articulate\Modules\Migrations\Generator\MigrationsCommandGenerator;
use Articulate\Schema\SchemaNaming;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DroppedTableRollbackTest extends DatabaseTestCase {
    private const TABLES = ['rollback_child', 'rollback_parent'];

    #[DataProvider('databaseProvider')]
    public function testDownRestoresDroppedTables(string $databaseName): void
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(self::TABLES);

        $id = match ($databaseName) {
            'mysql' => 'INT AUTO_INCREMENT',
            'pgsql' => 'SERIAL',
        };
        $connection->executeQuery(
            "CREATE TABLE rollback_parent (id {$id}, code VARCHAR(40) NOT NULL DEFAULT 'none', price DECIMAL(8,3), created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))"
        );
        $connection->executeQuery('CREATE UNIQUE INDEX rollback_parent_code ON rollback_parent (code)');
        $connection->executeQuery(
            'CREATE TABLE rollback_child (parent_id INT NOT NULL, position INT NOT NULL, PRIMARY KEY (parent_id, position), '
            . 'CONSTRAINT fk_rollback_child FOREIGN KEY (parent_id) REFERENCES rollback_parent (id) ON DELETE CASCADE)'
        );

        try {
            $before = $this->snapshot($connection);

            $this->migrateUpAndDown($connection);

            $this->assertEquals($before, $this->snapshot($connection));
            $connection->executeQuery("INSERT INTO rollback_parent (code) VALUES ('a')");
        } finally {
            $this->cleanUpTables(self::TABLES);
        }
    }

    private function migrateUpAndDown(Connection $connection): void
    {
        $comparator = new DatabaseSchemaComparator(SchemaReaderFactory::create($connection), new SchemaNaming());
        $generator = new MigrationsCommandGenerator($connection);
        $up = $down = [];

        foreach ($comparator->compareAll([]) as $result) {
            /** @var TableCompareResult $result */
            if (in_array($result->name, self::TABLES, true)) {
                array_push($up, ...$generator->generate($result));
                $down[] = $generator->rollback($result);
            }
        }

        foreach ([...$up, ...array_merge(...array_reverse($down))] as $statement) {
            $connection->executeQuery($statement);
        }
    }

    private function snapshot(Connection $connection): array
    {
        $reader = SchemaReaderFactory::create($connection);
        $snapshot = [];

        foreach (self::TABLES as $table) {
            $snapshot[$table] = [
                array_map(
                    fn (DatabaseColumn $c) => [$c->name, $c->fullType, $c->isNullable, $c->defaultValue, $c->isAutoIncrement],
                    $reader->getTableColumns($table)
                ),
                $reader->getPrimaryKeyColumns($table),
                $reader->getTableIndexes($table),
                $reader->getTableForeignKeys($table),
            ];
        }

        return $snapshot;
    }
}
