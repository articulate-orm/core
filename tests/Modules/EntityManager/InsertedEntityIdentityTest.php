<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Property;
use Articulate\Connection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Entity(tableName: 'iei_rows')]
class IeiRow {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    #[Property]
    public string $note = '';
}

class InsertedEntityIdentityTest extends DatabaseTestCase {
    /**
     * The harness transaction is rolled back so that flush() owns, commits and rolls back its own.
     */
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $connection->rollbackTransaction();
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(['iei_rows']);

        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $connection->executeQuery("CREATE TABLE iei_rows ({$id}, name VARCHAR(255) NOT NULL UNIQUE, note VARCHAR(255) NOT NULL)");

        return $connection;
    }

    protected function tearDown(): void
    {
        $this->cleanUpTables(['iei_rows']);

        parent::tearDown();
    }

    private function row(string $name, ?int $id = null): IeiRow
    {
        $row = new IeiRow();
        $row->id = $id;
        $row->name = $name;

        return $row;
    }

    private function queryById(EntityManager $em, int $id): ?IeiRow
    {
        return $em->createQueryBuilder(IeiRow::class)->where('id', $id)->getResult()[0] ?? null;
    }

    private function assertSameInstanceAndNoLostChange(Connection $connection, EntityManager $em, IeiRow $row): void
    {
        $found = $em->find(IeiRow::class, $row->id);
        $queried = $this->queryById($em, $row->id);

        $this->assertSame($row, $found);
        $this->assertSame($row, $queried);

        $row->name = 'renamed';
        $found->note = 'noted';
        $em->flush();

        $stored = $connection->executeQuery('SELECT name, note FROM iei_rows')->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertSame([['name' => 'renamed', 'note' => 'noted']], $stored);
    }

    #[DataProvider('databaseProvider')]
    public function testGeneratedId(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $row = $this->row('a');
        $em->persist($row);
        $em->flush();

        $this->assertSameInstanceAndNoLostChange($connection, $em, $row);
    }

    #[DataProvider('databaseProvider')]
    public function testAssignedId(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $row = $this->row('a', 42);
        $em->persist($row);
        $em->flush();

        $this->assertSameInstanceAndNoLostChange($connection, $em, $row);
    }

    #[DataProvider('databaseProvider')]
    public function testScopedUnitOfWork(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $scope = $em->createUnitOfWork();
        $row = $this->row('a');
        $scope->persist($row);
        $em->flush();

        $this->assertNull($em->getActiveUnitOfWork()->tryGetById(IeiRow::class, $row->id));
        $this->assertSameInstanceAndNoLostChange($connection, $em, $row);
    }

    #[DataProvider('databaseProvider')]
    public function testCallerOwnedTransaction(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $row = $this->row('a');

        $em->transactional(function (EntityManager $em) use ($row): void {
            $em->persist($row);
            $em->flush();
            $this->assertSame($row, $em->find(IeiRow::class, $row->id));
        });
    }

    #[DataProvider('databaseProvider')]
    public function testFailedFlushRegistersNothing(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $first = $this->row('same');
        $em->persist($first);
        $em->persist($this->row('same'));

        try {
            $em->flush();
            $this->fail('Expected a unique constraint violation');
        } catch (\PDOException) {
        }

        // The first insert got ID 1 before the second one failed.
        $this->assertNull($first->id);
        $this->assertNull($em->getActiveUnitOfWork()->tryGetById(IeiRow::class, 1));
        $this->assertNull($em->find(IeiRow::class, 1));
    }

    #[DataProvider('databaseProvider')]
    public function testClearAndDetachForgetTheInsertedInstance(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $detached = $this->row('a');
        $cleared = $this->row('b');
        $em->persist($detached);
        $em->persist($cleared);
        $em->flush();

        $em->detach($detached);
        $this->assertNotSame($detached, $em->find(IeiRow::class, $detached->id));
        $this->assertSame($cleared, $em->find(IeiRow::class, $cleared->id));

        $em->clear();
        $this->assertNotSame($cleared, $em->find(IeiRow::class, $cleared->id));
    }

    #[DataProvider('databaseProvider')]
    public function testRemoveAfterInsert(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $row = $this->row('a');
        $em->persist($row);
        $em->flush();
        $this->assertSame($row, $em->find(IeiRow::class, $row->id));

        $em->remove($row);
        $this->assertNull($em->getActiveUnitOfWork()->tryGetById(IeiRow::class, $row->id));
        $em->flush();

        $this->assertNull($em->find(IeiRow::class, $row->id));
    }
}
