<?php

namespace Articulate\Tests\Integration;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Property;
use Articulate\Attributes\Reflection\ReflectionEntity;
use Articulate\Connection;
use Articulate\Modules\Database\PostgresqlTypeMapper;
use Articulate\Modules\Database\SchemaComparator\DatabaseSchemaComparator;
use Articulate\Modules\Database\SchemaComparator\Models\TableCompareResult;
use Articulate\Modules\Database\SchemaReader\SchemaReaderFactory;
use Articulate\Modules\Migrations\Generator\PostgresqlMigrationGenerator;
use Articulate\Schema\SchemaNaming;
use Articulate\Tests\AbstractTestCase;

#[Entity(tableName: 'default_drift_documents')]
class DefaultDriftDocument {
    #[PrimaryKey]
    public int $id;

    #[Property(maxLength: 120, defaultValue: '')]
    public string $title = '';

    #[Property(maxLength: 120, defaultValue: "it's")]
    public string $quoted = "it's";

    #[Property(maxLength: 120, defaultValue: "first\nsecond")]
    public string $multiline = "first\nsecond";

    #[Property(maxLength: 120, defaultValue: 'draft')]
    public string $status = 'draft';
}

#[Entity(tableName: 'default_drift_documents')]
class ChangedDefaultDriftDocument {
    #[PrimaryKey]
    public int $id;

    #[Property(maxLength: 120, defaultValue: 'new')]
    public string $title = 'new';

    #[Property(maxLength: 120, defaultValue: 'new')]
    public string $quoted = 'new';

    #[Property(maxLength: 120, defaultValue: "first\nsecond")]
    public string $multiline = "first\nsecond";

    #[Property(maxLength: 120, defaultValue: 'draft')]
    public string $status = 'draft';
}

class PostgresqlDefaultValueDriftTest extends AbstractTestCase {
    private const TABLE = 'default_drift_documents';

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->getConnection('pgsql');
        $this->connection->executeQuery('DROP TABLE IF EXISTS "' . self::TABLE . '"');

        foreach ($this->diff(DefaultDriftDocument::class) as $result) {
            $this->connection->executeQuery($this->generator()->generate($result)[0]);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeQuery('DROP TABLE IF EXISTS "' . self::TABLE . '"');

        parent::tearDown();
    }

    public function testSecondDiffAfterMigrateIsEmpty(): void
    {
        $this->assertSame([], $this->diff(DefaultDriftDocument::class));
    }

    public function testRollbackRestoresOriginalDefaults(): void
    {
        $rollback = implode("\n", $this->generator()->rollback($this->diff(ChangedDefaultDriftDocument::class)[0]));

        $this->assertStringContainsString('ALTER COLUMN "title" SET DEFAULT \'\'', $rollback);
        $this->assertStringContainsString('ALTER COLUMN "quoted" SET DEFAULT \'it\'\'s\'', $rollback);
        $this->assertStringNotContainsString('::', $rollback);
    }

    private function generator(): PostgresqlMigrationGenerator
    {
        return new PostgresqlMigrationGenerator(new PostgresqlTypeMapper());
    }

    /**
     * @param class-string $entityClass
     * @return TableCompareResult[]
     */
    private function diff(string $entityClass): array
    {
        $comparator = new DatabaseSchemaComparator(SchemaReaderFactory::create($this->connection), new SchemaNaming());

        return array_values(array_filter(
            iterator_to_array($comparator->compareAll([new ReflectionEntity($entityClass)])),
            fn ($result) => $result->name === self::TABLE,
        ));
    }
}
