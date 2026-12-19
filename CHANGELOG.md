# Changelog

All notable changes to this project are documented in this file.

## [0.1.0] - 2026-12-19

Initial release.

### Added

- Reflection-based entity mapping with `#[Id]`, `#[Column]`, and `#[Sensitive]` attributes.
- `BaseRepository` with create, findById, findOneBy, findAll, update, and delete operations.
- Support for private/protected entity properties and public setters.
- Manual integer primary keys via `#[Column(autoIncrement: false)]` / `#[Id(autoIncrement: false)]`.
- `EntityCollection` and `TransactionManager`.
- Schema extraction from entities, including scalar/null default values.
- SQLite and MySQL/MariaDB migration SQL generation (initial schema, up/down migrations, snapshots).
- Migration CLI (`bin/migrate.php`) with `init`, `create`, `up`, `down`, `status`, `--to` support, config file, and `ORM_*` environment variables.
- Entity/repository scaffolding CLI (`bin/create.php`).
- SQLite table rebuild support for column changes, and MySQL constraint DDL for unique/primary-key changes.
- Test suite covering entity mapping, repositories, transactions, migrations, and CLI smoke tests.
- Env-gated MariaDB 10.11 integration suite with a local Podman runner, covering multi-statement initial migrations, rollback, custom migration tables, repository CRUD, and unique constraints.

### Fixed

- `TransactionManager::run()` no longer touches an already active outer transaction and preserves the original exception if the callback closes the transaction.
- Entity schema extraction ignores classes that do not extend `BaseEntity`.
- Schema extraction and repositories now share primary-key and column-name resolution.
- MySQL `CREATE TABLE` no longer emits duplicate `UNIQUE` constraints.
- Adding non-nullable columns with defaults works on populated tables.
- Non-public setters no longer cause errors during hydration.
