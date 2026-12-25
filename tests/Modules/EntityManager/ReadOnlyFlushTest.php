<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Lifecycle\PreUpdate;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToMany;
use Articulate\Attributes\Relations\MappingTable;
use Articulate\Connection;
use Articulate\Exceptions\ReadOnlyEntityException;
use Articulate\Modules\EntityManager\Collection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

enum RofStatus: string {
    case Active = 'active';
}

#[Entity(tableName: 'rof_rows', readOnly: true)]
class RofReadOnly {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    public int $preUpdateCalls = 0;

    #[PreUpdate]
    public function onPreUpdate(): void
    {
        $this->preUpdateCalls++;
    }
}

#[Entity(tableName: 'rof_rows')]
class RofWritable {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    public int $preUpdateCalls = 0;

    public ?RofReadOnly $touchOnUpdate = null;

    #[PreUpdate]
    public function onPreUpdate(): void
    {
        $this->preUpdateCalls++;

        if ($this->touchOnUpdate !== null) {
            $this->touchOnUpdate->name = 'touched';
        }
    }
}

#[Entity(tableName: 'rof_typed', readOnly: true)]
class RofTyped {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public bool $flag;

    #[Property]
    public DateTimeImmutable $createdAt;

    #[Property]
    public RofStatus $status;

    #[Property]
    public ?string $note = null;
}

#[Entity(tableName: 'rof_tags')]
class RofTag {
    #[PrimaryKey]
    public ?int $id = null;
}

#[Entity(tableName: 'rof_rows', readOnly: true)]
class RofTagged {
    #[PrimaryKey]
    public ?int $id = null;

    #[ManyToMany(targetEntity: RofTag::class, mappingTable: new MappingTable(name: 'rof_row_tags'))]
    public ?Collection $tags = null;
}

class ReadOnlyFlushTest extends DatabaseTestCase {
    private const TABLES = ['rof_row_tags', 'rof_tags', 'rof_rows', 'rof_typed'];

    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(self::TABLES);

        $id = match ($databaseName) {
            'mysql' => 'id INT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'id SERIAL PRIMARY KEY',
            default => throw new \InvalidArgumentException("Unsupported database: {$databaseName}"),
        };
        $dateTime = $databaseName === 'mysql' ? 'DATETIME' : 'TIMESTAMP';
        $bool = $databaseName === 'mysql' ? 'TINYINT(1)' : 'BOOLEAN';

        $connection->executeQuery("CREATE TABLE rof_rows ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE rof_typed ({$id}, flag {$bool} NOT NULL, created_at {$dateTime} NOT NULL, status VARCHAR(255) NOT NULL, note VARCHAR(255) NULL)");
        $connection->executeQuery("CREATE TABLE rof_tags ({$id})");
        $connection->executeQuery('CREATE TABLE rof_row_tags (rof_rows_id INT NOT NULL, rof_tags_id INT NOT NULL)');
        $connection->executeQuery("INSERT INTO rof_rows (id, name) VALUES (1, 'one'), (2, 'two')");
        $connection->executeQuery('INSERT INTO rof_tags (id) VALUES (1)');

        return $connection;
    }

    /**
     * @return list<string>
     */
    private function names(Connection $connection): array
    {
        return $connection->executeQuery('SELECT name FROM rof_rows ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function assertReadOnlyThrow(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected ReadOnlyEntityException');
        } catch (ReadOnlyEntityException) {
            $this->addToAssertionCount(1);
        }
    }

    #[DataProvider('databaseProvider')]
    public function testDirtyReadOnlyEntityBlocksWholeFlush(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $writable = $em->find(RofWritable::class, 1);
        $readOnly = $em->find(RofReadOnly::class, 2);
        $writable->name = 'changed';
        $readOnly->name = 'changed';

        $this->assertReadOnlyThrow(fn () => $em->flush());
        $this->assertReadOnlyThrow(fn () => $em->getActiveUnitOfWork()->getChangeSets());
        $this->assertSame(['one', 'two'], $this->names($connection));
        $this->assertSame(0, $writable->preUpdateCalls);
        $this->assertSame(0, $readOnly->preUpdateCalls);
    }

    #[DataProvider('databaseProvider')]
    public function testDirtyReadOnlyEntityInScopedUnitOfWorkBlocksWholeFlush(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $writable = $em->find(RofWritable::class, 1);
        $writable->name = 'changed';
        $em->setActiveUnitOfWork($em->createUnitOfWork());
        $readOnly = $em->find(RofReadOnly::class, 2);
        $readOnly->name = 'changed';

        $this->assertReadOnlyThrow(fn () => $em->flush());
        $this->assertSame(['one', 'two'], $this->names($connection));
        $this->assertSame(0, $writable->preUpdateCalls);
    }

    #[DataProvider('databaseProvider')]
    public function testReadOnlyEntityDirtiedByAnotherEntitysPreUpdateThrows(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $writable = $em->find(RofWritable::class, 1);
        $readOnly = $em->find(RofReadOnly::class, 2);
        $writable->name = 'changed';
        $writable->touchOnUpdate = $readOnly;

        $this->assertReadOnlyThrow(fn () => $em->flush());
        $this->assertSame(['one', 'two'], $this->names($connection));
        $this->assertSame(0, $readOnly->preUpdateCalls);
    }

    #[DataProvider('databaseProvider')]
    public function testUnchangedReadOnlyEntitiesFlush(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $flag = $databaseName === 'mysql' ? '1' : 'TRUE';
        $connection->executeQuery("INSERT INTO rof_typed (id, flag, created_at, status) VALUES (1, {$flag}, '2026-01-02 03:04:05', 'active')");
        $connection->executeQuery('INSERT INTO rof_row_tags VALUES (1, 1)');
        $em = new EntityManager($connection);

        $em->find(RofReadOnly::class, 2);
        $em->find(RofTyped::class, 1);
        $em->createQueryBuilder(RofTyped::class)->getResult();
        $tagged = $em->find(RofTagged::class, 1);
        $this->assertCount(1, $tagged->tags);
        $writable = $em->find(RofWritable::class, 1);
        $writable->name = 'changed';

        $em->flush();

        $this->assertSame(['changed', 'two'], $this->names($connection));
    }

    #[DataProvider('databaseProvider')]
    public function testChangedManyToManyOnReadOnlyEntityThrows(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $tagged = $em->find(RofTagged::class, 1);
        $tagged->tags->add($em->find(RofTag::class, 1));
        $writable = $em->find(RofWritable::class, 2);
        $writable->name = 'changed';

        $this->assertReadOnlyThrow(fn () => $em->flush());
        $this->assertSame(['one', 'two'], $this->names($connection));
        $this->assertEquals(0, $connection->executeQuery('SELECT COUNT(*) FROM rof_row_tags')->fetchColumn());
    }

    #[DataProvider('databaseProvider')]
    public function testReadOnlyProxyCannotBeWritten(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $proxy = $em->getReference(RofReadOnly::class, 1);

        $this->assertReadOnlyThrow(fn () => $em->persist($proxy));
        $this->assertReadOnlyThrow(fn () => $em->remove($proxy));
        $this->assertSame(['one', 'two'], $this->names($connection));
    }
}
