# ORM (Antigravity Edition)

A lightweight Object-Relational Mapper (ORM) for PHP 8.1+, focusing on simplicity, naming conventions, and built-in migration support.

## Requirements

- PHP 8.1 or newer with `PDO`
- SQLite or MySQL/MariaDB (`pdo_sqlite` / `pdo_mysql`)

## Core Features

- **Reflection-based Mapping**: Automatic property-to-column mapping.
- **Support for Private Properties**: Clean encapsulation with full access for the ORM.
- **Attribute-based Metadata**: Fine-grained control with `#[Id]`, `#[Column]`, and `#[Sensitive]` (excluded from `toArray()`, still persisted).
- **Integrated Migrations**: Automatic schema extraction and SQL generation (Up/Down support for SQLite and MySQL/MariaDB).
- **Type Validation**: Built-in validation including support for numeric strings from databases.

## Usage

### 1. Define your Entity

Entities extend `BaseEntity`. Use attributes to define your schema.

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
    private string $username = '';

    #[Column(name: 'email_address')]
    private string $email = '';

    #[Sensitive]
    private string $password = '';

    // Getters and setters are supported but optional for the ORM
    public function getId(): int { return $this->id; }
    public function getUsername(): string { return $this->username; }
}
```

**Entity requirements and conventions:**

- Entities must extend `Orm\Entity\BaseEntity`.
- Hydration calls `new $entityClass()` without arguments, so a required constructor with non-optional parameters is not supported.
- Table names are derived from the class name: the `Entity` suffix is removed, the name is converted to snake_case and an `s` is appended (`UserEntity` / `User` -> `users`). Irregular plurals are not inflected automatically; override `resolveTableName()` in the repository when needed.
- Property names are used as column names unless `#[Column(name: '...')]` is set. Property names are not automatically converted to snake_case.
- A single primary key is supported: the property marked with `#[Id]`, or a property named `id` if no `#[Id]` is present.
- `int` primary keys are treated as auto-increment by default. Use `#[Column(autoIncrement: false)]` or `#[Id(autoIncrement: false)]` for manually assigned integer IDs.
- Scalar and `null` PHP property default values are included in the extracted schema as SQL defaults.

**Attribute reference:**

| Attribute | Options | Purpose |
|---|---|---|
| `#[Id]` | `autoIncrement` (`?bool`) | Marks the primary key property. |
| `#[Column]` | `name`, `type`, `unique`, `nullable`, `autoIncrement` | Overrides column name/type and constraints. |
| `#[Sensitive]` | — | Excludes the property from `toArray()`, but still persists/loads it. |

### 2. Define your Repository

Repositories handle database operations. By convention, `App\Repository\UserRepository` maps to `App\Entity\UserEntity` and table `users`. Override the protected `resolveEntityClass()` and `resolveTableName()` methods if your naming differs.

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

Aliases for manually assigned integer primary keys:

```php
#[Id]
#[Column(autoIncrement: false)]
private int $id;
// or #[Id(autoIncrement: false)]
```

### Serialization and Sensitive Fields

- `toArray()` excludes properties marked `#[Sensitive]` and is intended for output/serialization.
- `fromArray()` maps all provided columns, including sensitive ones. Filter untrusted input before calling it.
- Repositories use `toPersistenceArray()` internally, so sensitive fields are still persisted and loaded.
- A public `setX()` method is called for a property when present; non-public setters are ignored in favor of direct property hydration.
- `findOneBy()` accepts either a property name or its mapped column name and rejects unknown identifiers.

### 4. Transactions

```php
use Orm\Transaction\TransactionManager;

$transactions = new TransactionManager($pdo);
$result = $transactions->run(function (PDO $pdo): mixed {
    // perform queries
    return 'done';
});
```

- `run()` commits on success and rolls back on exception, then rethrows the original exception.
- If a transaction is already active, `run()` throws a `RuntimeException` without touching the outer transaction.
- Nested transactions/savepoints are not supported. The callback must not close the transaction itself.

### 5. Migration System

The ORM can automatically manage your database schema. SQL generation supports SQLite and MySQL/MariaDB, selected automatically from the DSN.

```bash
# Initialize the schema (creates initial up/down migration and per-migration snapshot)
php bin/migrate.php init

# After changing your Entities, create a new migration
php bin/migrate.php create

# Run pending migrations (including the initial schema)
php bin/migrate.php up

# Apply migrations only up to a version
php bin/migrate.php up --to=20231027_120000

# Revert migrations down to (but not including) a version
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

**Migration limitations to be aware of:**

- SQLite cannot alter/drop columns in place; column changes are applied by rebuilding the affected table and copying common columns.
- MySQL/MariaDB DDL is not transactional. A failing migration can leave the schema partially changed without being recorded as applied; review generated SQL and keep backups.
- SQLite and MySQL/MariaDB migration files are applied as a whole with `PDO::exec()`. On MariaDB this relies on PDO MySQL multi-statement support, which is enabled by default; if an environment disables `PDO::MYSQL_ATTR_MULTI_STATEMENTS`, multi-statement migration files will fail.
- There is no migration lock for concurrent CLI processes.
- Renaming a property/table is not detected as a rename; it becomes a drop + add.
- Adding a non-nullable property without a default to a table that already contains rows will fail. Give the property a default value, make it nullable, or migrate data first.
- Column renames are not detected; only column/table add/drop, type/nullability/default changes, unique changes, and primary-key changes are handled.
- Foreign keys and non-unique indexes are not generated.

## Known Limitations

- No relations/joins/eager loading, foreign-key support, or composite primary keys.
- No built-in value-object/enum/date-time conversion; unknown PHP types map to `TEXT` and type validation is limited to built-in scalar/array/class checks.
- Table-name pluralization is intentionally simple (appends `s`).
- `bin/create.php` uses the first PSR-4 mapping in the project `composer.json` and expects a simple entity name.
- Generated migrations are plain SQL files and snapshots; do not edit snapshot files manually.

## Testing

```bash
composer test
# or
vendor/bin/phpunit
```

The default suite runs on SQLite (including in-memory databases) and covers entity mapping, repositories, transactions, migration workflows, CLI scripts, and MySQL/MariaDB SQL generation.

### MariaDB integration suite

An env-gated integration suite exercises the full migration and CRUD workflow against a real MariaDB 10.11 server:

```bash
composer test:integration
# or
tests/Integration/run-mariadb.sh
```

The runner requires local [Podman](https://podman.io/) and a PHP `pdo_mysql` extension. It starts a temporary `mariadb:10.11` container, waits for readiness, exports `ORM_TEST_MYSQL_DSN`, `ORM_TEST_MYSQL_USER`, and `ORM_TEST_MYSQL_PASSWORD`, then runs `phpunit.integration.xml.dist`. The default PHPUnit config excludes `tests/Integration`, so regular test runs stay SQLite-only and fast.

Override container settings with `ORM_MARIADB_IMAGE`, `ORM_MARIADB_CONTAINER`, `ORM_MARIADB_DATABASE`, `ORM_MARIADB_USER`, `ORM_MARIADB_PASSWORD`, and `ORM_MARIADB_ROOT_PASSWORD`; set `ORM_KEEP_MARIADB=1` to keep the container after the run. To point the suite at an existing MariaDB/MySQL server instead, run:

```bash
ORM_TEST_MYSQL_DSN='mysql:host=127.0.0.1;port=3306;dbname=orm_test;charset=utf8mb4' \
ORM_TEST_MYSQL_USER=orm \
ORM_TEST_MYSQL_PASSWORD=orm \
vendor/bin/phpunit -c phpunit.integration.xml.dist
```

Without `ORM_TEST_MYSQL_DSN`, all integration tests are skipped. The suite covers `init`/`up`/`down` with a multi-statement initial migration file, custom migration table support, repository CRUD operations, and unique-constraint enforcement. MySQL/MariaDB migration SQL generation is additionally covered by the default SQLite-based unit tests.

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

## Versioning

The package is currently pre-1.0; see [CHANGELOG.md](CHANGELOG.md) for release notes. Public APIs may still change before 1.0.

## License

LGPL-2.1-only. See [LICENSE](LICENSE).
