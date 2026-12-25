<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Lifecycle\PostLoad;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToOne;
use Articulate\Connection;
use Articulate\Exceptions\EntityNotFoundException;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Entity(tableName: 'er_owners')]
class ErOwner {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    #[Property]
    public string $note = '';
}

#[Entity(tableName: 'er_owners')]
final class ErReadonlyKeyOwner {
    #[PrimaryKey]
    // @phpstan-ignore property.uninitializedReadonly (set by the ORM through reflection)
    public readonly int $id;

    #[Property]
    public string $name;
}

#[Entity(tableName: 'er_owners')]
class ErShoutingOwner {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    #[PostLoad]
    public function onPostLoad(): void
    {
        $this->name = strtoupper($this->name);
    }
}

#[Entity(tableName: 'er_owners')]
class ErKeyOnlyOwner {
    #[PrimaryKey]
    public int $id;
}

#[Entity(tableName: 'er_items')]
class ErLazyItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $title;

    #[ManyToOne(targetEntity: ErOwner::class, column: 'owner_id', nullable: true, lazy: true)]
    public ?ErOwner $owner = null;
}

#[Entity(tableName: 'er_items')]
class ErItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $title;

    #[ManyToOne(targetEntity: ErOwner::class, column: 'owner_id', nullable: true)]
    public ?ErOwner $owner = null;
}

class EntityReferenceTest extends DatabaseTestCase {
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(['er_items', 'er_owners']);

        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $connection->executeQuery("CREATE TABLE er_owners ({$id}, name VARCHAR(255) NOT NULL, note VARCHAR(255) NOT NULL DEFAULT '')");
        $connection->executeQuery("CREATE TABLE er_items ({$id}, title VARCHAR(255) NOT NULL, owner_id INT NULL)");
        $connection->executeQuery("INSERT INTO er_owners (id, name) VALUES (1, 'ann'), (2, 'bob')");

        return $connection;
    }

    /**
     * @return list<string>
     */
    private function owners(Connection $connection): array
    {
        return $connection->executeQuery('SELECT name FROM er_owners ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function isLoaded(object $entity): bool
    {
        return !(new \ReflectionClass($entity))->isUninitializedLazyObject($entity);
    }

    #[DataProvider('databaseProvider')]
    public function testReferenceIsAnUnloadedInstanceOfTheEntityClass(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));
        $reference = $em->getReference(ErOwner::class, '1');

        $this->assertSame(ErOwner::class, $reference::class);
        $this->assertSame(1, $reference->id);
        $this->assertFalse($this->isLoaded($reference));
        $this->assertSame($reference, $em->find(ErOwner::class, 1));
        $this->assertSame($reference, $em->createQueryBuilder(ErOwner::class)->where('id', 1)->getResult()[0]);

        $em->flush();
        $this->assertFalse($this->isLoaded($reference));

        $this->assertSame('ann', $reference->name);
        $this->assertTrue($this->isLoaded($reference));
    }

    #[DataProvider('databaseProvider')]
    public function testWritingAReferenceIsSaved(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $reference = $em->getReference(ErOwner::class, 1);

        $reference->name = 'changed';
        $em->flush();
        $this->assertSame(['changed', 'bob'], $this->owners($connection));

        $connection->executeQuery("UPDATE er_owners SET note = 'other writer' WHERE id = 1");
        $em->flush();
        $this->assertSame('other writer', $connection->executeQuery('SELECT note FROM er_owners WHERE id = 1')->fetchColumn());
    }

    #[DataProvider('databaseProvider')]
    public function testReferenceAsForeignKey(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $owner = $em->getReference(ErOwner::class, 2);

        $item = new ErItem();
        $item->title = 'new';
        $item->owner = $owner;
        $em->persist($item);
        $em->flush();
        $this->assertEquals(2, $connection->executeQuery('SELECT owner_id FROM er_items')->fetchColumn());

        $item->owner = $em->getReference(ErOwner::class, 1);
        $em->flush();
        $this->assertEquals(1, $connection->executeQuery('SELECT owner_id FROM er_items')->fetchColumn());
        $this->assertFalse($this->isLoaded($owner));
        $this->assertFalse($this->isLoaded($item->owner));
    }

    #[DataProvider('databaseProvider')]
    public function testRemovingAReference(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $em->remove($em->getReference(ErOwner::class, 1));
        $em->flush();

        $this->assertSame(['bob'], $this->owners($connection));
    }

    #[DataProvider('databaseProvider')]
    public function testMissingRowThrowsOnFirstRead(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));
        $reference = $em->getReference(ErOwner::class, 99);

        try {
            (new \ReflectionClass($reference))->initializeLazyObject($reference);
            $this->fail('Expected EntityNotFoundException');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(EntityNotFoundException::class, $e);
        }

        $this->assertFalse($this->isLoaded($reference));
        $em->flush();
    }

    #[DataProvider('databaseProvider')]
    public function testReferenceStaysInItsUnitOfWorkWhenLoadedUnderAnother(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $first = $em->getActiveUnitOfWork();
        $reference = $em->getReference(ErOwner::class, 1);

        $scope = $em->createUnitOfWork();
        $em->setActiveUnitOfWork($scope);
        $this->assertSame('ann', $reference->name);

        $this->assertNull($scope->tryGetById(ErOwner::class, 1));
        $this->assertSame($reference, $first->tryGetById(ErOwner::class, 1));

        $reference->name = 'changed';
        $em->flush();
        $this->assertSame(['changed', 'bob'], $this->owners($connection));
    }

    #[DataProvider('databaseProvider')]
    public function testDetachedReferenceLoadsWithoutBeingTrackedAgain(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $reference = $em->getReference(ErOwner::class, 1);
        $em->detach($reference);

        $this->assertSame('ann', $reference->name);
        $this->assertNull($em->getActiveUnitOfWork()->tryGetById(ErOwner::class, 1));

        $reference->name = 'changed';
        $em->flush();
        $this->assertSame(['ann', 'bob'], $this->owners($connection));
    }

    #[DataProvider('databaseProvider')]
    public function testChangeByPostLoadOfAReferenceIsAChange(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));
        $reference = $em->getReference(ErShoutingOwner::class, 1);

        $this->assertSame('ANN', $reference->name);
        $this->assertSame(['name' => 'ANN'], $em->getActiveUnitOfWork()->getEntityChangeSet($reference));
    }

    #[DataProvider('databaseProvider')]
    public function testReferenceToAFinalClassWithReadonlyKey(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));
        $reference = $em->getReference(ErReadonlyKeyOwner::class, 1);

        $this->assertSame(1, $reference->id);
        $this->assertSame('ann', $reference->name);
    }

    #[DataProvider('databaseProvider')]
    public function testReferenceToAKeyOnlyEntityIsNotDirty(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));
        $reference = $em->getReference(ErKeyOnlyOwner::class, 1);

        $this->assertSame([], $em->getActiveUnitOfWork()->getEntityChangeSet($reference));
    }

    #[DataProvider('databaseProvider')]
    public function testLazyManyToOneLoadsOnFirstRead(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $connection->executeQuery("INSERT INTO er_items (id, title, owner_id) VALUES (1, 'one', 1), (2, 'two', 2)");

        foreach ([
            static fn (EntityManager $em) => $em->find(ErLazyItem::class, 1),
            static fn (EntityManager $em) => $em->findAll(ErLazyItem::class)[0],
        ] as $load) {
            $em = new EntityManager($connection);
            $item = $load($em);

            $this->assertNotNull($item->owner);
            $this->assertFalse($this->isLoaded($item->owner));
            $this->assertSame([], $em->getActiveUnitOfWork()->getEntityChangeSet($item));
            $this->assertSame('ann', $item->owner->name);
        }

        $item->title = 'renamed';
        $em->flush();
        $this->assertEquals(1, $connection->executeQuery('SELECT owner_id FROM er_items WHERE id = 1')->fetchColumn());
    }
}
