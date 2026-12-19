# ORM (Antigravity Edition)

A lightweight Object-Relational Mapper (ORM) for PHP 8.1+, focusing on simplicity, naming conventions, and built-in migration support.

## Core Features

- **Reflection-based Mapping**: Automatic property-to-column mapping.
- **Support for Private Properties**: Clean encapsulation with full access for the ORM.
- **Attribute-based Metadata**: Fine-grained control with `#[Id]`, `#[Column]`, and `#[Sensitive]` (excluded from `toArray()`, still persisted).
- **Integrated Migrations**: Automatic schema extraction and SQL generation (Up/Down support).
- **Type Validation**: Built-in validation including support for numeric strings from databases.

## Usage

### 1. Define your Entity

Entities should extend `BaseEntity`. Use attributes to define your schema.

```php
use Orm\Entity\BaseEntity;
use Orm\Attribute\Id;
use Orm\Attribute\Column;
use Orm\Attribute\Sensitive;

class UserEntity extends BaseEntity
{
    #[Id]
    private int $id;

    #[Column(unique: true)]
    private string $username;

    #[Column(name: 'email_address')]
    private string $email;

    #[Sensitive]
    private string $password;

    // Getters and setters are supported but optional for the ORM
    public function getId(): int { return $this->id; }
    public function getUsername(): string { return $this->username; }
}
```

*Note: Table names are derived from the entity class name in snake_case plural form (e.g., `UserEntity` or `User` -> `users`).*

### 2. Define your Repository

Repositories handle database operations.

```php
use Orm\Repository\BaseRepository;

class UserRepository extends BaseRepository 
{
    // Custom query methods can be added here
}
```

### 3. Database Operations

```php
$pdo = new PDO('sqlite:db.sqlite');
$repo = new UserRepository($pdo);

// Create
$user = new UserEntity();
$user->fromArray([
    'username' => 'johndoe',
    'email_address' => 'john@example.com',
    'password' => 'secret123'
]);
$repo->create($user);

// Entity with a manually assigned integer primary key:
// use #[Column(autoIncrement: false)] or #[Id(autoIncrement: false)].

// Find
$foundUser = $repo->findById($user->getId());

// Update
$foundUser->fromArray(['username' => 'john_fixed']);
$repo->update($foundUser);

// Delete
$repo->delete($foundUser->getId());

// Find All
$allUsers = $repo->findAll(limit: 10, offset: 0); // Returns EntityCollection
```

### Serialization and Sensitive Fields

- `toArray()` excludes properties marked `#[Sensitive]` and is intended for output/serialization.
- `fromArray()` maps all provided columns, including sensitive ones. Filter untrusted input before calling it.
- Repositories use `toPersistenceArray()` internally, so sensitive fields are still persisted and loaded.
- `findOneBy()` accepts either a property name or its mapped column name and rejects unknown identifiers.

### 4. Migration System

The ORM can automatically manage your database schema. SQL generation supports SQLite and MySQL/MariaDB, selected automatically from the DSN.

```bash
# Initialize the schema (creates initial up/down migration and per-migration snapshot)
php bin/migrate.php init

# After changing your Entities, create a new migration
php bin/migrate.php create

# Run pending migrations (including the initial schema)
php bin/migrate.php up

# Revert migrations
php bin/migrate.php down --to=20231027_120000

# Check status
php bin/migrate.php status
```

For a real project, configure the CLI with an `orm.config.php` file in the project root (or `ORM_*` environment variables):

```php
<?php
// orm.config.php
return [
    'entity_namespace' => 'App\\Entity',
    'entity_path' => 'src/Entity',
    'migrations_path' => 'migrations',
    'dsn' => 'sqlite:var/app.sqlite',
    // 'schema_state_file' => 'migrations/_last_schema.json',
    // 'db_user' => null,
    // 'db_pass' => null,
    // 'migration_table' => '_migrations',
];
```

Supported environment variables: `ORM_ENTITY_NAMESPACE`, `ORM_ENTITY_PATH`, `ORM_MIGRATIONS_PATH`, `ORM_SCHEMA_STATE_FILE`, `ORM_DSN`, `ORM_DB_USER`, `ORM_DB_PASS`, `ORM_MIGRATION_TABLE`.

`_last_schema.json` tracks the schema of the last applied migration. Each migration also stores its target schema in `<version>_schema.json`, so you can generate several migrations before applying them.

## Recommended Composer Scripts

Add these to your `composer.json` for easier access:

```json
{
  "scripts": {
    "migrate": "vendor/bin/migrate.php",
    "create-entity": "vendor/bin/create.php entity"
  }
}
```

## Installation

```bash
composer require looserouting/orm
```

## License

LGPL-2.1-only. See [LICENSE](LICENSE).