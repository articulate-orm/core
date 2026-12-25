<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Lifecycle\PostPersist;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToMany;
use Articulate\Attributes\Relations\MappingTable;
use Articulate\Attributes\Relations\MappingTableProperty;
use Articulate\Collection\MappingCollection;
use Articulate\Connection;
use Articulate\Modules\EntityManager\Collection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

#[Entity(tableName: 'ffs_tags')]
class FfsTag {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name = '';
}

#[Entity(tableName: 'ffs_posts')]
class FfsPost {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $title = '';

    /** @var Collection|array<int, FfsTag>|null */
    #[ManyToMany(targetEntity: FfsTag::class, mappingTable: new MappingTable(name: 'ffs_post_tags'))]
    public Collection|array|null $tags = null;

    #[ManyToMany(
        targetEntity: FfsTag::class,
        mappingTable: new MappingTable(name: 'ffs_post_labels', properties: [new MappingTableProperty(name: 'note', type: 'string')])
    )]
    public ?MappingCollection $labels = null;
}

#[Entity(tableName: 'ffs_tags')]
class FfsUninitializedKeyTag {
    #[PrimaryKey]
    public int $id;

    #[Property]
    public string $name = '';
}

/** Persisted last so that the flush fails after every write has run. */
#[Entity(tableName: 'ffs_bombs')]
class FfsBomb {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name = 'boom';

    public bool $armed = true;

    #[PostPersist]
    public function onPostPersist(): void
    {
        if ($this->armed) {
            throw new RuntimeException('boom');
        }
    }
}

class FailedFlushStateTest extends DatabaseTestCase {
    private const TABLES = ['ffs_post_tags', 'ffs_post_labels', 'ffs_posts', 'ffs_tags', 'ffs_bombs'];

    /** The harness transaction is rolled back so that flush() owns, commits and rolls back its own. */
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $connection->rollbackTransaction();
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(self::TABLES);

        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $connection->executeQuery("CREATE TABLE ffs_tags ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE ffs_posts ({$id}, title VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE ffs_bombs ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery('CREATE TABLE ffs_post_tags (ffs_posts_id INT NOT NULL, ffs_tags_id INT NOT NULL)');
        $connection->executeQuery('CREATE TABLE ffs_post_labels (ffs_posts_id INT NOT NULL, ffs_tags_id INT NOT NULL, note VARCHAR(255))');
        $connection->executeQuery("INSERT INTO ffs_tags (name) VALUES ('php'), ('sql')");
        $connection->executeQuery("INSERT INTO ffs_posts (title) VALUES ('old')");

        return $connection;
    }

    protected function tearDown(): void
    {
        $this->cleanUpTables(self::TABLES);

        parent::tearDown();
    }

    private function failThenRetry(EntityManager $em): void
    {
        $bomb = new FfsBomb();
        $em->persist($bomb);

        try {
            $em->flush();
            $this->fail('Expected the flush to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertNull($bomb->id);
        $bomb->armed = false;
        $em->flush();
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(Connection $connection, string $sql): array
    {
        return $connection->executeQuery($sql)->fetchAll(\PDO::FETCH_NUM);
    }

    #[DataProvider('databaseProvider')]
    public function testRetryWritesMappingRowsOfANewOwner(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $post = new FfsPost();
        $post->tags = new Collection([]);
        $post->tags->add($em->find(FfsTag::class, 1));
        $em->persist($post);

        $this->failThenRetry($em);

        $this->assertEquals([[$post->id, 1]], $this->rows($connection, 'SELECT * FROM ffs_post_tags'));
        $this->assertFalse($post->tags->isDirty());
    }

    #[DataProvider('databaseProvider')]
    public function testRetryWritesMappingRowsOfAPlainArray(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $tag = $em->find(FfsTag::class, 2);
        $post = new FfsPost();
        $post->tags = [$tag];
        $em->persist($post);

        $this->failThenRetry($em);

        $this->assertEquals([[$post->id, 2]], $this->rows($connection, 'SELECT * FROM ffs_post_tags'));
    }

    #[DataProvider('databaseProvider')]
    public function testRetryRepeatsChangesToALoadedCollection(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $connection->executeQuery('INSERT INTO ffs_post_tags VALUES (1, 1)');
        $em = new EntityManager($connection);
        $post = $em->find(FfsPost::class, 1);
        $post->tags->remove($post->tags->first());
        $post->tags->add($em->find(FfsTag::class, 2));

        $this->failThenRetry($em);

        $this->assertEquals([[1, 2]], $this->rows($connection, 'SELECT * FROM ffs_post_tags'));
    }

    #[DataProvider('databaseProvider')]
    public function testRetryRepeatsPivotDataChanges(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $connection->executeQuery("INSERT INTO ffs_post_labels VALUES (1, 1, 'before')");
        $em = new EntityManager($connection);
        $post = $em->find(FfsPost::class, 1);
        $post->labels->first()->setPivotValue('note', 'after');
        $post->labels->add($em->find(FfsTag::class, 2));

        $this->failThenRetry($em);

        $this->assertEquals(
            [[1, 'after'], [2, null]],
            $this->rows($connection, 'SELECT ffs_tags_id, note FROM ffs_post_labels ORDER BY ffs_tags_id')
        );
    }

    #[DataProvider('databaseProvider')]
    public function testFailedFlushTakesBackGeneratedIds(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $nullable = new FfsTag();
        $uninitialized = new FfsUninitializedKeyTag();
        $assigned = new FfsTag();
        $assigned->id = 50;
        $em->persist($nullable);
        $em->persist($uninitialized);
        $em->persist($assigned);
        $em->persist(new FfsBomb());

        try {
            $em->flush();
            $this->fail('Expected the flush to fail');
        } catch (RuntimeException) {
        }

        $this->assertNull($nullable->id);
        $this->assertFalse((new \ReflectionProperty($uninitialized, 'id'))->isInitialized($uninitialized));
        $this->assertSame(50, $assigned->id);
    }

    #[DataProvider('databaseProvider')]
    public function testFailedFlushInsideACallerTransactionRestoresToo(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);
        $post = new FfsPost();
        $post->tags = new Collection([]);
        $post->tags->add($em->find(FfsTag::class, 1));
        $em->persist($post);
        $bomb = new FfsBomb();
        $em->persist($bomb);

        try {
            $em->transactional(fn (EntityManager $em) => $em->flush());
            $this->fail('Expected the flush to fail');
        } catch (RuntimeException) {
        }

        $this->assertNull($post->id);
        $bomb->armed = false;
        $em->transactional(fn (EntityManager $em) => $em->flush());

        $this->assertEquals([[$post->id, 1]], $this->rows($connection, 'SELECT * FROM ffs_post_tags'));
    }

    public function testRestoringKeepsChangesMadeSinceTheCapture(): void
    {
        [$writtenThenRemoved, $removed, $later] = [new FfsTag(), new FfsTag(), new FfsTag()];
        $collection = (new Collection([$removed]))->markClean();
        $collection->add($writtenThenRemoved)->remove($removed);
        $restore = $collection->captureChanges();
        $collection->markClean();

        $collection->remove($writtenThenRemoved)->add($later);
        $restore();

        // Never committed, so there is nothing to delete for the item added and then removed.
        $this->assertSame([$later], $collection->getAddedItems());
        $this->assertSame([$removed], $collection->getRemovedItems());
        $this->assertTrue($collection->isDirty());
    }
}
