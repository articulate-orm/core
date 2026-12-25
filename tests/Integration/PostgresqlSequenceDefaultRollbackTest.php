<?php

namespace Articulate\Tests\Integration;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Reflection\ReflectionEntity;
use Articulate\Connection;
use Articulate\Modules\Database\PostgresqlTypeMapper;
use Articulate\Modules\Database\SchemaComparator\DatabaseSchemaComparator;
use Articulate\Modules\Database\SchemaComparator\Models\TableCompareResult;
use Articulate\Modules\Database\SchemaReader\SchemaReaderFactory;
use Articulate\Modules\Migrations\Generator\PostgresqlMigrationGenerator;
use Articulate\Schema\SchemaNaming;
use Articulate\Tests\AbstractTestCase;

#[Entity(tableName: 'sequence_rollback_items')]
class SequenceRollbackItem {
    #[PrimaryKey]
    public int $id;
}

class PostgresqlSequenceDefaultRollbackTest extends AbstractTestCase {
    private const TABLE = 'sequence_rollback_items';

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->getConnection('pgsql');
        $this->connection->executeQuery('DROP TABLE IF EXISTS ' . self::TABLE);
    }

    protected function tearDown(): void
    {
        $this->connection->executeQuery('DROP TABLE IF EXISTS ' . self::TABLE);

        parent::tearDown();
    }

    public function testSerialPrimaryKeyDefaultIsNotDrift(): void
    {
        $this->connection->executeQuery('CREATE TABLE ' . self::TABLE . ' (id SERIAL PRIMARY KEY)');

        $this->assertSame([], $this->diff());
    }

    public function testRollbackRestoresDroppedSerialColumn(): void
    {
        $this->connection->executeQuery('CREATE TABLE ' . self::TABLE . ' (id INT PRIMARY KEY, counter SERIAL)');

        $this->migrateUpAndDown();

        $this->assertColumnIsGenerated('counter', '(id) VALUES (1)');
    }

    /**
     * @return TableCompareResult[]
     */
    private function diff(): array
    {
        $comparator = new DatabaseSchemaComparator(SchemaReaderFactory::create($this->connection), new SchemaNaming());

        return array_values(array_filter(
            iterator_to_array($comparator->compareAll([new ReflectionEntity(SequenceRollbackItem::class)])),
            fn (TableCompareResult $result) => $result->name === self::TABLE,
        ));
    }

    private function migrateUpAndDown(): void
    {
        $generator = new PostgresqlMigrationGenerator(new PostgresqlTypeMapper());
        $results = $this->diff();

        $this->assertCount(1, $results);

        foreach ([...$generator->generate($results[0]), ...$generator->rollback($results[0])] as $statement) {
            $this->connection->executeQuery($statement);
        }
    }

    private function assertColumnIsGenerated(string $column, string $insert): void
    {
        $value = $this->connection
            ->executeQuery('INSERT INTO ' . self::TABLE . ' ' . $insert . ' RETURNING ' . $column)
            ->fetchColumn();

        $this->assertSame(1, $value);
    }
}
