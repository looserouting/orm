<?php
namespace TEST;

use PHPUnit\Framework\TestCase;
use Orm\Repository\BaseRepository;
use Orm\Entity\BaseEntity;
use Orm\Attribute\Id;
use Orm\Attribute\Column;
use Orm\Attribute\Sensitive;

class RepoDummyEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;
    public string $name = '';

    #[Sensitive]
    public string $password = '';

    public function __construct(array $data = [])
    {
        $this->fromArray($data + ['id' => 0, 'name' => '', 'password' => '']);
    }
}

class RepoDummyRepository extends BaseRepository {}

class CustomPkEntity extends BaseEntity
{
    #[Id]
    #[Column(name: 'custom_id')]
    public int $id = 0;
    public string $title = '';
}

class CustomPkRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return CustomPkEntity::class; }
    protected function resolveTableName(): string { return 'custom_pks'; }
}

class UuidEntity extends BaseEntity
{
    #[Id]
    public string $id = '';
    public string $label = '';
}

class UuidRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return UuidEntity::class; }
    protected function resolveTableName(): string { return 'uuids'; }
}

class OnlyIdEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;
}

class OnlyIdRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return OnlyIdEntity::class; }
    protected function resolveTableName(): string { return 'only_ids'; }
}

class MappedEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;

    #[Column(name: 'email_address')]
    public string $email = '';
}

class MappedEntityRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return MappedEntity::class; }
    protected function resolveTableName(): string { return 'mapped_entities'; }
}

class PrivateUserEntity extends BaseEntity
{
    #[Id]
    private int $id = 0;

    #[Column(unique: true)]
    private string $username = '';

    #[Column(name: 'email_address')]
    private string $email = '';

    #[Sensitive]
    private string $password = '';

    public function getId(): int { return $this->id; }
    public function getUsername(): string { return $this->username; }
    public function getEmail(): string { return $this->email; }
    public function getPassword(): string { return $this->password; }
}

class PrivateUserRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return PrivateUserEntity::class; }
    protected function resolveTableName(): string { return 'private_users'; }
}

class ManualIntPkEntity extends BaseEntity
{
    #[Id]
    #[Column(autoIncrement: false)]
    public int $id = 0;
    public string $title = '';
}

class ManualIntPkRepository extends BaseRepository
{
    protected function resolveEntityClass(): string { return ManualIntPkEntity::class; }
    protected function resolveTableName(): string { return 'manual_int_pks'; }
}

class BaseRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private RepoDummyRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE repo_dummys (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, password TEXT NOT NULL)');
        $this->repo = new RepoDummyRepository($this->pdo);
    }

    public function testConstructSetsProps()
    {
        $this->assertInstanceOf(RepoDummyRepository::class, $this->repo);
    }

    public function testCreateAndFindById()
    {
        $entity = new RepoDummyEntity(['name' => 'foo']);
        $this->repo->create($entity);

        $this->assertGreaterThan(0, $entity->id);

        $found = $this->repo->findById($entity->id);
        $this->assertInstanceOf(RepoDummyEntity::class, $found);
        $this->assertEquals('foo', $found->name);
    }

    public function testSensitivePasswordRoundTrip()
    {
        $entity = new RepoDummyEntity(['name' => 'foo', 'password' => '  s3cret  ']);
        $this->repo->create($entity);

        $found = $this->repo->findById($entity->id);
        $this->assertInstanceOf(RepoDummyEntity::class, $found);
        $this->assertSame('  s3cret  ', $found->password);
        $this->assertArrayNotHasKey('password', $found->toArray());

        $found->password = 'changed';
        $this->repo->update($found);
        $reloaded = $this->repo->findById($entity->id);
        $this->assertSame('changed', $reloaded->password);
    }

    public function testUpdate()
    {
        $entity = new RepoDummyEntity(['name' => 'bar']);
        $this->repo->create($entity);

        $entity->name = 'baz';
        $this->repo->update($entity);

        $found = $this->repo->findById($entity->id);
        $this->assertEquals('baz', $found->name);
    }

    public function testDelete()
    {
        $entity = new RepoDummyEntity(['name' => 'todelete']);
        $this->repo->create($entity);

        $id = $entity->id;
        $this->repo->delete($id);

        $found = $this->repo->findById($id);
        $this->assertNull($found);
    }

    public function testFindAll()
    {
        $this->repo->create(new RepoDummyEntity(['name' => 'eins']));
        $this->repo->create(new RepoDummyEntity(['name' => 'zwei']));
        $this->repo->create(new RepoDummyEntity(['name' => 'drei']));

        $all = $this->repo->findAll();
        $this->assertCount(3, $all);

        $names = array_map(fn($e) => $e->name, iterator_to_array($all));
        $this->assertContains('eins', $names);
        $this->assertContains('zwei', $names);
        $this->assertContains('drei', $names);
    }

    public function testFindAllWithLimitAndOffset()
    {
        $this->repo->create(new RepoDummyEntity(['name' => 'eins']));
        $this->repo->create(new RepoDummyEntity(['name' => 'zwei']));
        $this->repo->create(new RepoDummyEntity(['name' => 'drei']));

        $page = $this->repo->findAll(limit: 2, offset: 1);
        $this->assertCount(2, $page);
    }

    public function testFindAllOffsetWithoutLimitThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->findAll(offset: 1);
    }

    public function testCustomPrimaryKeyColumn()
    {
        $this->pdo->exec('CREATE TABLE custom_pks (custom_id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
        $repo = new CustomPkRepository($this->pdo);

        $entity = new CustomPkEntity();
        $entity->fromArray(['title' => 'hello']);
        $repo->create($entity);
        $this->assertGreaterThan(0, $entity->id);

        $found = $repo->findById($entity->id);
        $this->assertInstanceOf(CustomPkEntity::class, $found);
        $this->assertSame('hello', $found->title);

        $found->title = 'updated';
        $repo->update($found);
        $this->assertSame('updated', $repo->findById($entity->id)->title);

        $repo->delete($entity->id);
        $this->assertNull($repo->findById($entity->id));
    }

    public function testManualStringPrimaryKey()
    {
        $this->pdo->exec('CREATE TABLE uuids (id VARCHAR(36) PRIMARY KEY, label TEXT NOT NULL)');
        $repo = new UuidRepository($this->pdo);

        $entity = new UuidEntity();
        $entity->fromArray(['id' => 'uuid-123', 'label' => 'x']);
        $repo->create($entity);

        $this->assertSame('uuid-123', $entity->id);
        $found = $repo->findById('uuid-123');
        $this->assertInstanceOf(UuidEntity::class, $found);
        $this->assertSame('x', $found->label);
    }

    public function testEmptyInsertThrows()
    {
        $this->pdo->exec('CREATE TABLE only_ids (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $repo = new OnlyIdRepository($this->pdo);

        $this->expectException(\InvalidArgumentException::class);
        $repo->create(new OnlyIdEntity());
    }

    public function testEmptyUpdateThrows()
    {
        $this->pdo->exec('CREATE TABLE only_ids (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $repo = new OnlyIdRepository($this->pdo);

        $entity = new OnlyIdEntity();
        $entity->id = 1;

        $this->expectException(\InvalidArgumentException::class);
        $repo->update($entity);
    }

    public function testFindOneByRejectsInjectedProperty()
    {
        $this->repo->create(new RepoDummyEntity(['name' => 'admin']));

        $this->expectException(\InvalidArgumentException::class);
        $this->repo->findOneBy('1 = 1 OR id', 'does-not-exist');
    }

    public function testFindOneByAcceptsPropertyAndColumnNames()
    {
        $this->pdo->exec('CREATE TABLE mapped_entities (id INTEGER PRIMARY KEY AUTOINCREMENT, email_address TEXT NOT NULL)');
        $repo = new MappedEntityRepository($this->pdo);

        $entity = new MappedEntity();
        $entity->fromArray(['email_address' => 'a@example.com']);
        $repo->create($entity);

        $byProperty = $repo->findOneBy('email', 'a@example.com');
        $byColumn = $repo->findOneBy('email_address', 'a@example.com');
        $this->assertInstanceOf(MappedEntity::class, $byProperty);
        $this->assertSame('a@example.com', $byColumn->email);
    }

    public function testPrivatePropertiesRoundTrip()
    {
        $this->pdo->exec('CREATE TABLE private_users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, email_address TEXT NOT NULL, password TEXT NOT NULL)');
        $repo = new PrivateUserRepository($this->pdo);

        $user = new PrivateUserEntity();
        $user->fromArray([
            'username' => 'johndoe',
            'email_address' => 'john@example.com',
            'password' => 'secret123',
        ]);
        $repo->create($user);

        $this->assertGreaterThan(0, $user->getId());
        $found = $repo->findById($user->getId());
        $this->assertInstanceOf(PrivateUserEntity::class, $found);
        $this->assertSame('johndoe', $found->getUsername());
        $this->assertSame('john@example.com', $found->getEmail());
        $this->assertSame('secret123', $found->getPassword());
        $this->assertArrayNotHasKey('password', $found->toArray());
    }

    public function testManualIntegerPrimaryKeyIsNotTreatedAsAutoIncrement()
    {
        $this->pdo->exec('CREATE TABLE manual_int_pks (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
        $repo = new ManualIntPkRepository($this->pdo);

        $entity = new ManualIntPkEntity();
        $entity->fromArray(['id' => 42, 'title' => 'manual']);
        $repo->create($entity);
        $this->assertSame(42, $entity->id);

        $found = $repo->findById(42);
        $this->assertInstanceOf(ManualIntPkEntity::class, $found);
        $this->assertSame('manual', $found->title);

        $found->title = 'updated';
        $repo->update($found);
        $this->assertSame('updated', $repo->findById(42)->title);
        $this->assertNull($repo->findById(43));
    }

    public function testAutoIncrementEntityPreservesExplicitlyAssignedId()
    {
        $entity = new RepoDummyEntity(['name' => 'explicit', 'id' => 99]);
        $this->repo->create($entity);

        $this->assertSame(99, $entity->id);
        $found = $this->repo->findById(99);
        $this->assertInstanceOf(RepoDummyEntity::class, $found);
        $this->assertSame('explicit', $found->name);
    }
}
