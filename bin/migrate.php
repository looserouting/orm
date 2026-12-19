#!/usr/bin/env php
<?php
use Orm\Migration\Migration;

$autoloadPaths = [
    $GLOBALS['_composer_autoload_path'] ?? null,
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../autoload.php',
    getcwd() . '/vendor/autoload.php',
];
$autoloaded = false;
foreach ($autoloadPaths as $autoloadPath) {
    if (is_string($autoloadPath) && is_file($autoloadPath)) {
        require_once $autoloadPath;
        $autoloaded = true;
        break;
    }
}
if (!$autoloaded) {
    fwrite(STDERR, "Unable to locate the Composer autoloader.\n");
    exit(1);
}

/**
 * Optional project configuration: create `orm.config.php` in the project root
 * (current working directory) returning an array with any of:
 *
 *   entity_namespace, entity_path, migrations_path, schema_state_file,
 *   dsn, db_user, db_pass, migration_table
 *
 * The same values can be overridden via environment variables prefixed with
 * ORM_ (for example ORM_DSN, ORM_ENTITY_NAMESPACE, ORM_MIGRATIONS_PATH).
 */
$config = [];
$configFile = getcwd() . '/orm.config.php';
if (is_file($configFile)) {
    $loaded = require $configFile;
    if (is_array($loaded)) {
        $config = $loaded;
    }
}

function ormConfigValue(string $key, mixed $default): mixed
{
    global $config;
    $env = getenv('ORM_' . strtoupper($key));
    if ($env !== false && $env !== '') {
        return $env;
    }
    if (array_key_exists($key, $config) && $config[$key] !== null) {
        return $config[$key];
    }
    return $default;
}

function ormResolvePath(mixed $path): string
{
    $path = (string)$path;
    if ($path === '' || $path[0] === '/') {
        return $path;
    }
    return getcwd() . '/' . $path;
}

$entityNamespace = (string)ormConfigValue('entity_namespace', 'Orm\Entity');
$entityPath = ormResolvePath(ormConfigValue('entity_path', __DIR__ . '/../src/Entity'));
$migrationsPath = ormResolvePath(ormConfigValue('migrations_path', __DIR__ . '/../migrations'));
$schemaStateFile = ormResolvePath(ormConfigValue('schema_state_file', $migrationsPath . '/_last_schema.json'));
$dbDsn = (string)ormConfigValue('dsn', 'sqlite:' . __DIR__ . '/../db.sqlite');
if (str_starts_with($dbDsn, 'sqlite:')) {
    $sqlitePath = substr($dbDsn, 7);
    if ($sqlitePath !== '' && $sqlitePath !== ':memory:' && $sqlitePath[0] !== '/') {
        $dbDsn = 'sqlite:' . ormResolvePath($sqlitePath);
    }
}
$dbUser = ormConfigValue('db_user', null);
$dbPass = ormConfigValue('db_pass', null);
$migrationTable = (string)ormConfigValue('migration_table', '_migrations');

$usage = <<<USAGE
Usage:
  php migrate.php init                # Erstellt initiales Schema-SQL und Snapshot
  php migrate.php create              # Erzeugt Up/Down-Migration durch Schema-Vergleich
  php migrate.php status              # Zeigt angewendete und verfügbare Migrationen
  php migrate.php up [--to=VERSION]   # Führt Up-Migrationen bis zu einer Version aus
  php migrate.php down [--to=VERSION] # Führt Down-Migrationen bis zu einer Version aus

Konfiguration: orm.config.php im Projektverzeichnis oder ORM_* Umgebungsvariablen.
USAGE;

$cmd = $argv[1] ?? null;
if (!$cmd || !in_array($cmd, ['init', 'create', 'status', 'up', 'down'], true)) {
    echo $usage . PHP_EOL;
    exit(1);
}

try {
    $migration = new Migration(
        $entityNamespace,
        $entityPath,
        $migrationsPath,
        $schemaStateFile,
        $dbDsn,
        $dbUser,
        $dbPass,
        $migrationTable
    );

    switch ($cmd) {
        case 'init':
            $migration->init();
            break;
        case 'create':
            $migration->create();
            break;
        case 'status':
            $migration->status();
            break;
        case 'up':
            $toVersion = null;
            foreach ($argv as $arg) {
                if (str_starts_with($arg, '--to=')) {
                    $toVersion = substr($arg, 5);
                }
            }
            $migration->up($toVersion);
            break;
        case 'down':
            $toVersion = null;
            foreach ($argv as $arg) {
                if (str_starts_with($arg, '--to=')) {
                    $toVersion = substr($arg, 5);
                }
            }
            $migration->down($toVersion);
            break;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
