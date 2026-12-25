<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Property;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Modules\Repository\RepositoryFactory;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Entity(tableName: 'rfs_users')]
class RfsUser {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;
}

class RepositoryFactorySetupTest extends DatabaseTestCase {
    #[DataProvider('databaseProvider')]
    public function testMissingFactoryMessageShowsTheCallThatFixesIt(string $databaseName): void
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);
        $this->cleanUpTables(['rfs_users']);
        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';
        $connection->executeQuery("CREATE TABLE rfs_users ({$id}, name VARCHAR(255) NOT NULL)");

        $em = new EntityManager($connection);
        $user = new RfsUser();
        $user->name = 'Jane';
        $em->persist($user);
        $em->flush();

        try {
            $em->getRepository(RfsUser::class);
            $this->fail('Expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'No RepositoryFactory configured. Call $em->setRepositoryFactory(new RepositoryFactory($em)) first.',
                $e->getMessage()
            );
        }

        $em->setRepositoryFactory(new RepositoryFactory($em));

        $this->assertSame($user, $em->getRepository(RfsUser::class)->find($user->id));
    }
}
