<?php

namespace Articulate\Tests\Modules\QueryBuilder;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToOne;
use Articulate\Attributes\Relations\MorphTo;
use Articulate\Attributes\Relations\OneToMany;
use Articulate\Connection;
use Articulate\Modules\EntityManager\Collection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[Entity(tableName: 'qbr_owners')]
class QbrOwner {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    #[OneToMany(targetEntity: QbrItem::class, ownedBy: 'owner')]
    public ?Collection $items = null;
}

#[Entity(tableName: 'qbr_items')]
class QbrItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $title;

    #[ManyToOne(targetEntity: QbrOwner::class, referencedBy: 'items', column: 'owner_id', nullable: true)]
    public ?QbrOwner $owner = null;
}

#[Entity(tableName: 'qbr_items')]
class QbrLazyItem {
    #[PrimaryKey]
    public ?int $id = null;

    #[ManyToOne(targetEntity: QbrOwner::class, column: 'owner_id', nullable: true, lazy: true)]
    public ?QbrOwner $owner = null;
}

#[Entity(tableName: 'qbr_notes')]
class QbrNote {
    #[PrimaryKey]
    public ?int $id = null;

    #[MorphTo]
    public ?object $subject = null;
}

class QueryBuilderRelationHydrationTest extends DatabaseTestCase {
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(['qbr_notes', 'qbr_items', 'qbr_owners']);

        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $connection->executeQuery("CREATE TABLE qbr_owners ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE qbr_items ({$id}, title VARCHAR(255) NOT NULL, owner_id INT NULL)");
        $connection->executeQuery("CREATE TABLE qbr_notes ({$id}, subject_type VARCHAR(255), subject_id INT)");
        $connection->executeQuery("INSERT INTO qbr_owners (id, name) VALUES (1, 'ann')");
        $connection->executeQuery("INSERT INTO qbr_items (id, title, owner_id) VALUES (1, 'one', 1), (2, 'two', 1)");
        $connection->executeQuery('INSERT INTO qbr_notes (id, subject_type, subject_id) VALUES (1, ?, 1)', [QbrOwner::class]);

        return $connection;
    }

    #[DataProvider('databaseProvider')]
    public function testEagerAndLazyRelationsAreLoaded(string $databaseName): void
    {
        $em = new EntityManager($this->prepare($databaseName));

        $eager = $em->createQueryBuilder(QbrItem::class)->where('id', 1)->getResult()[0];
        $lazy = $em->createQueryBuilder(QbrLazyItem::class)->where('id', 1)->getResult()[0];
        $morph = $em->createQueryBuilder(QbrNote::class)->getResult()[0];

        $this->assertSame('ann', $eager->owner->name);
        $this->assertSame('ann', $lazy->owner->name);
        $this->assertSame('ann', $morph->subject->name);
    }

    #[DataProvider('databaseProvider')]
    public function testLoadedRelationCanBeCleared(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $item = $em->createQueryBuilder(QbrItem::class)->where('id', 1)->getResult()[0];

        $item->owner = null;
        $em->flush();

        $this->assertNull($connection->executeQuery('SELECT owner_id FROM qbr_items WHERE id = 1')->fetchColumn());
    }

    #[DataProvider('databaseProvider')]
    public function testBackReferenceIsTheSameInstanceAsItsParent(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);

        foreach ([
            static fn (EntityManager $em) => $em->find(QbrOwner::class, 1),
            static fn (EntityManager $em) => $em->createQueryBuilder(QbrOwner::class)->getResult()[0],
        ] as $load) {
            $em = new EntityManager($connection);
            $owner = $load($em);

            $this->assertCount(2, $owner->items);
            foreach ($owner->items as $item) {
                $this->assertSame($owner, $item->owner);
            }
            $this->assertSame($owner, $em->find(QbrOwner::class, 1));
        }
    }

    #[DataProvider('databaseProvider')]
    public function testRowCachedByQueryKeepsItsRelations(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $pool = new ArrayAdapter();

        (new EntityManager($connection, secondLevelCache: $pool))
            ->createQueryBuilder(QbrItem::class)->where('id', 1)->cacheable()->getResult();

        $item = (new EntityManager($connection, secondLevelCache: $pool))->find(QbrItem::class, 1);

        $this->assertSame('ann', $item->owner->name);
    }
}
