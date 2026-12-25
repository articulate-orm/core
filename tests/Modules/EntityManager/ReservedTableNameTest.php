<?php

namespace Articulate\Tests\Modules\EntityManager;

use Articulate\Attributes\Entity;
use Articulate\Attributes\Indexes\PrimaryKey;
use Articulate\Attributes\Property;
use Articulate\Attributes\Relations\ManyToMany;
use Articulate\Attributes\Relations\MappingTable;
use Articulate\Attributes\Version;
use Articulate\Connection;
use Articulate\Modules\EntityManager\Collection;
use Articulate\Modules\EntityManager\EntityManager;
use Articulate\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Entity(tableName: 'order')]
class RtnOrder {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;
}

#[Entity(tableName: 'user')]
class RtnUser {
    #[PrimaryKey]
    public ?int $id = null;

    #[Property]
    public string $name;

    #[Version]
    public int $version = 0;

    #[ManyToMany(targetEntity: RtnOrder::class, mappingTable: new MappingTable(name: 'group'))]
    public ?Collection $orders = null;
}

class ReservedTableNameTest extends DatabaseTestCase {
    private function prepare(string $databaseName): Connection
    {
        $connection = $this->getConnection($databaseName);
        $this->setCurrentDatabase($connection, $databaseName);

        $q = $databaseName === 'mysql' ? '`' : '"';
        $id = $databaseName === 'mysql' ? 'id INT AUTO_INCREMENT PRIMARY KEY' : 'id SERIAL PRIMARY KEY';

        foreach (['group', 'user', 'order'] as $table) {
            $connection->executeQuery("DROP TABLE IF EXISTS {$q}{$table}{$q}");
        }

        $connection->executeQuery("CREATE TABLE {$q}order{$q} ({$id}, name VARCHAR(255) NOT NULL)");
        $connection->executeQuery("CREATE TABLE {$q}user{$q} ({$id}, name VARCHAR(255) NOT NULL, version INT NOT NULL DEFAULT 0)");
        $connection->executeQuery("CREATE TABLE {$q}group{$q} (user_id INT NOT NULL, order_id INT NOT NULL)");

        return $connection;
    }

    #[DataProvider('databaseProvider')]
    public function testReservedWordsWorkAsTableNames(string $databaseName): void
    {
        $connection = $this->prepare($databaseName);
        $em = new EntityManager($connection);

        $order = new RtnOrder();
        $order->name = 'first';
        $user = new RtnUser();
        $user->name = 'jane';
        $user->orders = new Collection([]);
        $user->orders->add($order);
        $em->persist($order);
        $em->persist($user);
        $em->flush();

        $em->clear();
        $user = $em->find(RtnUser::class, $user->id);
        $this->assertSame('jane', $user->name);
        $this->assertCount(1, $user->orders);

        $user->name = 'joan';
        $em->flush();
        $em->refresh($user);
        $this->assertSame('joan', $user->name);

        $joined = $em->createQueryBuilder(RtnUser::class)
            ->from('user', 'u')
            ->join('group g', 'g.user_id = u.id')
            ->leftJoin('order', 'g.order_id > 0')
            ->getResult();
        $this->assertCount(1, $joined);
        $this->assertCount(1, $em->createQueryBuilder(RtnOrder::class)->crossJoin('group')->getResult());

        $em->clear();
        $em->createQueryBuilder()->insert('order')->values(['name' => 'second'])->execute();
        $em->createQueryBuilder()->update('order')->set('name', 'renamed')->where('name', 'second')->execute();
        $em->createQueryBuilder()->delete('order')->where('name', 'renamed')->execute();
        $this->assertCount(1, $em->createQueryBuilder(RtnOrder::class)->getResult());

        $em->remove($em->find(RtnUser::class, $user->id));
        $em->remove($em->find(RtnOrder::class, $order->id));
        $em->flush();
        $this->assertNull($em->find(RtnUser::class, $user->id));
    }
}
