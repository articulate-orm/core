<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Lifecycle\PostLoad;
use Articulate\Attributes\Lifecycle\PreUpdate;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToOne;
use Articulate\Attributes\Version;
use Articulate\Connection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use DateTime;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

enum DtStatus: string {
    case Active = 'active';
}

#[Entity(tableName: 'dt_owners')]
class DtOwner {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name = '';
}

#[Entity(tableName: 'dt_items')]
class DtItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public bool $flag;

    #[Property]
    public DateTimeImmutable $createdAt;

    #[Property]
    public DateTime $touchedAt;

    #[Property]
    public DtStatus $status;

    #[ManyToOne(targetEntity: DtOwner::class, column: 'owner_id', nullable: true)]
    public ?DtOwner $owner = null;

    public int $preUpdateCalls = 0;

    #[PreUpdate]
    public function onPreUpdate(): void
    {
        $this->preUpdateCalls++;
    }
}

#[Entity(tableName: 'dt_items')]
class DtVersionedItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public bool $flag;

    #[Version]
    public int $version = 0;

    #[ManyToOne(targetEntity: DtOwner::class, column: 'owner_id', nullable: true)]
    public ?DtOwner $owner = null;
}

#[Entity(tableName: 'dt_owners')]
class DtPostLoadOwner {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name = '';

    #[PostLoad]
    public function onPostLoad(): void
    {
        $this->name = strtoupper($this->name);
    }
}

class DirtyTrackingTest extends DatabaseTestCase {
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(['dt_items', 'dt_owners']);

        $mysql = $databaseName === 'mysql';
        $id = $mysql ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $dateTime = $mysql ? 'DATETIME' : 'TIMESTAMP';
        $bool = $mysql ? 'TINYINT(1)' : 'BOOLEAN';
        $true = $mysql ? '1' : 'TRUE';

        $connection->executeQuery("CREATE TABLE dt_owners ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE dt_items ({$id}, flag {$bool} NOT NULL, created_at {$dateTime} NOT NULL, touched_at {$dateTime} NOT NULL, status VARCHAR(255) NOT NULL, version INT NOT NULL DEFAULT 0, owner_id INT NULL)");
        $connection->executeQuery("INSERT INTO dt_owners (id, name) VALUES (1, 'ann'), (2, 'bob')");
        $connection->executeQuery("INSERT INTO dt_items (id, flag, created_at, touched_at, status, owner_id) VALUES (1, {$true}, '2026-01-02 03:04:05', '2026-01-02 03:04:05', 'active', 1)");

        if (!$mysql) {
            $connection->executeQuery("SELECT setval('dt_owners_id_seq', 2)");
        }

        return $connection;
    }

    private function column(Connection $connection, string $column): mixed
    {
        return $connection->executeQuery("SELECT {$column} FROM dt_items WHERE id = 1")->fetchColumn();
    }

    #[DataProvider('databaseProvider')]
    public function testUntouchedEntityIsNotDirty(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);

        foreach ([
            static fn (EntityManager $em) => $em->find(DtItem::class, 1),
            static fn (EntityManager $em) => $em->createQueryBuilder(DtItem::class)->getResult()[0],
        ] as $load) {
            $em = new EntityManager($connection);
            $item = $load($em);
            $this->assertSame([], $em->getActiveUnitOfWork()->getEntityChangeSet($item));

            $em->flush();
            $this->assertSame(0, $item->preUpdateCalls);
        }
    }

    #[DataProvider('databaseProvider')]
    public function testMutableDateChangedInPlaceIsWritten(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $item = $em->find(DtItem::class, 1);

        $item->touchedAt->modify('+1 day');
        $em->flush();
        $this->assertStringStartsWith('2026-01-03', $this->column($connection, 'touched_at'));

        $item->touchedAt->modify('+1 day');
        $em->flush();
        $this->assertStringStartsWith('2026-01-04', $this->column($connection, 'touched_at'));
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function relationCases(): array
    {
        $cases = [];
        foreach (['mysql', 'pgsql'] as $database) {
            foreach ([DtItem::class, DtVersionedItem::class] as $class) {
                $cases["{$database} " . substr(strrchr($class, '\\'), 1)] = [$database, $class];
            }
        }

        return $cases;
    }

    #[DataProvider('relationCases')]
    public function testRelationOnlyChangeIsWritten(string $databaseName, string $class): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $item = $em->find($class, 1);

        $item->owner = $em->find(DtOwner::class, 2);
        $em->flush();
        $this->assertEquals(2, $this->column($connection, 'owner_id'));

        $item->owner = null;
        $em->flush();
        $this->assertNull($this->column($connection, 'owner_id'));
    }

    #[DataProvider('relationCases')]
    public function testRelationToEntityInsertedByTheSameFlushIsWritten(string $databaseName, string $class): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $item = $em->find($class, 1);

        $owner = new DtOwner();
        $owner->name = 'new';
        $scope = $em->createUnitOfWork();
        $scope->persist($owner);
        $item->owner = $owner;

        $em->flush();

        $this->assertEquals($owner->id, $this->column($connection, 'owner_id'));
    }

    #[DataProvider('databaseProvider')]
    public function testChangeMadeByPostLoadIsStillAChange(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);

        foreach ([
            static fn (EntityManager $em) => $em->find(DtPostLoadOwner::class, 1),
            static fn (EntityManager $em) => $em->createQueryBuilder(DtPostLoadOwner::class)->where('id', 1)->getResult()[0],
        ] as $load) {
            $em = new EntityManager($connection);
            $owner = $load($em);

            $this->assertSame(['name' => 'ANN'], $em->getActiveUnitOfWork()->getEntityChangeSet($owner));
        }
    }
}
