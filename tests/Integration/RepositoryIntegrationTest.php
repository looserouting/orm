<?php

use Orm\Tests\Integration\Fixtures\Entity\IntegrationUserEntity;
use Orm\Tests\Integration\Fixtures\Repository\IntegrationUserRepository;

class RepositoryIntegrationTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        [$migration] = $this->createMigration();
        $this->quiet(fn () => $migration->init());
        $this->quiet(fn () => $migration->up());
    }

    public function testCrudRoundTrip(): void
    {
        $repo = new IntegrationUserRepository($this->pdo);

        $user = new IntegrationUserEntity();
        $user->fromArray([
            'username' => 'alice',
            'email_address' => 'alice@example.com',
            'active' => true,
            'nickname' => null,
        ]);
        $repo->create($user);
        $this->assertGreaterThan(0, $user->getId());

        $found = $repo->findById($user->getId());
        $this->assertInstanceOf(IntegrationUserEntity::class, $found);
        $this->assertSame('alice', $found->getUsername());
        $this->assertSame('alice@example.com', $found->getEmail());
        $this->assertTrue($found->isActive());
        $this->assertNull($found->getNickname());

        $byProperty = $repo->findOneBy('username', 'alice');
        $this->assertInstanceOf(IntegrationUserEntity::class, $byProperty);
        $this->assertSame($user->getId(), $byProperty->getId());

        $byColumn = $repo->findOneBy('email_address', 'alice@example.com');
        $this->assertInstanceOf(IntegrationUserEntity::class, $byColumn);
        $this->assertSame($user->getId(), $byColumn->getId());

        $second = new IntegrationUserEntity();
        $second->fromArray([
            'username' => 'bob',
            'email_address' => 'bob@example.com',
            'active' => false,
            'nickname' => 'Bobby',
        ]);
        $repo->create($second);
        $this->assertGreaterThan(0, $second->getId());
        $this->assertNotSame($user->getId(), $second->getId());

        $all = $repo->findAll();
        $this->assertCount(2, $all);

        $page = $repo->findAll(limit: 1, offset: 1);
        $this->assertCount(1, $page);

        $found->fromArray(['username' => 'alice_updated', 'nickname' => 'Al']);
        $repo->update($found);

        $reloaded = $repo->findById($found->getId());
        $this->assertInstanceOf(IntegrationUserEntity::class, $reloaded);
        $this->assertSame('alice_updated', $reloaded->getUsername());
        $this->assertSame('Al', $reloaded->getNickname());
        $this->assertSame('alice@example.com', $reloaded->getEmail());

        $repo->delete($second->getId());
        $this->assertNull($repo->findById($second->getId()));
        $remaining = $repo->findAll();
        $this->assertCount(1, $remaining);
        $this->assertSame('alice_updated', $remaining->all()[0]->getUsername());
    }

    public function testUniqueConstraintIsEnforced(): void
    {
        $repo = new IntegrationUserRepository($this->pdo);

        $first = new IntegrationUserEntity();
        $first->fromArray([
            'username' => 'duplicate',
            'email_address' => 'first@example.com',
        ]);
        $repo->create($first);

        $second = new IntegrationUserEntity();
        $second->fromArray([
            'username' => 'duplicate',
            'email_address' => 'second@example.com',
        ]);

        $this->expectException(PDOException::class);
        $repo->create($second);
    }
}
