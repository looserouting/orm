<?php

namespace Orm\Migration;

use PDO;
use RuntimeException;
use Throwable;

class Migration
{
    private string $entityNamespace;
    private string $entityPath;
    private string $migrationsPath;
    private string $schemaStateFile;
    private string $dbDsn;
    private ?string $dbUser;
    private ?string $dbPass;
    private string $migrationTable;
    private SqlDialect $dialect;

    public function __construct(
        string $entityNamespace,
        string $entityPath,
        string $migrationsPath,
        string $schemaStateFile,
        string $dbDsn,
        ?string $dbUser,
        ?string $dbPass,
        string $migrationTable = '_migrations'
    ) {
        $this->entityNamespace = $entityNamespace;
        $this->entityPath = $entityPath;
        $this->migrationsPath = rtrim($migrationsPath, '/');
        $this->schemaStateFile = $schemaStateFile;
        $this->dbDsn = $dbDsn;
        $this->dbUser = $dbUser;
        $this->dbPass = $dbPass;
        $this->migrationTable = $migrationTable;
        $this->dialect = SqlDialect::fromDsn($dbDsn);
    }

    public function init(): void
    {
        $initialUp = $this->migrationsPath . '/0001_initial_schema_up.sql';
        $initialDown = $this->migrationsPath . '/0001_initial_schema_down.sql';
        $existingMigrations = array_merge(
            glob($this->migrationsPath . '/*_up.sql') ?: [],
            glob($this->migrationsPath . '/*_down.sql') ?: [],
            glob($this->migrationsPath . '/*_schema.json') ?: []
        );
        if (file_exists($initialUp) || file_exists($initialDown)
            || file_exists($this->schemaStateFile) || $existingMigrations !== []) {
            throw new RuntimeException('Schema is already initialized. Remove existing migrations and snapshots before running init.');
        }

        echo "Extrahiere Entity-Schema...\n";
        $extractor = new EntitySchemaExtractor($this->entityNamespace, $this->entityPath);
        $schema = $extractor->extractSchema();

        echo "Generiere initiales CREATE TABLE SQL...\n";
        $generator = new InitialSchemaSqlGenerator($this->dialect);
        $sql = $generator->generate($schema);
        $downSql = $generator->generateDown($schema);

        $this->writeFile($initialUp, $sql);
        $this->writeFile($initialDown, $downSql);
        $snapshotFile = $this->getSchemaSnapshotFile('0001');
        $this->writeFile($snapshotFile, json_encode($schema, JSON_PRETTY_PRINT));

        echo "Initiales Schema geschrieben nach: $initialUp\n";
        echo "Rollback-Schema geschrieben nach: $initialDown\n";
        echo "Schema-Snapshot gespeichert: $snapshotFile\n";
    }

    public function create(): void
    {
        $oldSchema = $this->loadLatestSchema();
        echo "Lade vorheriges Schema...\n";

        echo "Extrahiere aktuelles Entity-Schema...\n";
        $extractor = new EntitySchemaExtractor($this->entityNamespace, $this->entityPath);
        $newSchema = $extractor->extractSchema();

        $comparator = new SchemaComparator();
        $diffs = $comparator->compare($oldSchema, $newSchema);

        if (empty($diffs['up'])) {
            echo "Keine Änderungen erkannt. Keine Migration erzeugt.\n";
            return;
        }

        $generator = new MigrationSqlGenerator($this->dialect);
        $upSql = $generator->generate($diffs['up']);
        $downSql = $generator->generate($diffs['down']);

        $version = $this->generateUniqueVersion();
        $upFile = $this->migrationsPath . "/{$version}_migration_up.sql";
        $downFile = $this->migrationsPath . "/{$version}_migration_down.sql";
        $snapshotFile = $this->getSchemaSnapshotFile($version);

        $this->writeFile($upFile, $upSql);
        $this->writeFile($downFile, $downSql);
        $this->writeFile($snapshotFile, json_encode($newSchema, JSON_PRETTY_PRINT));

        echo "Up-Migration geschrieben nach: $upFile\n";
        echo "Down-Migration geschrieben nach: $downFile\n";
        echo "Schema-Snapshot gespeichert: $snapshotFile\n";
    }

    public function status(): void
    {
        $pdo = $this->getPdo();
        $this->ensureMigrationTable($pdo);

        $applied = $this->getAppliedVersions($pdo);
        $appliedSet = array_flip($applied);

        echo "Angewendete Migrationen:\n";
        foreach ($applied as $version) {
            echo "  $version\n";
        }

        echo "\nVerfügbare Migrationen:\n";
        foreach ($this->getMigrationFiles('up') as $file) {
            $version = $this->getVersionFromFilename($file);
            if ($version === null) {
                continue;
            }
            $state = isset($appliedSet[$version]) ? 'angewendet' : 'ausstehend';
            echo "  $version [$state]\n";
        }
    }

    public function up(?string $toVersion = null): void
    {
        $pdo = $this->getPdo();
        $this->ensureMigrationTable($pdo);

        $applied = $this->getAppliedVersions($pdo);
        $appliedSet = array_flip($applied);

        foreach ($this->getMigrationFiles('up') as $file) {
            $version = $this->getVersionFromFilename($file);
            if ($version === null || isset($appliedSet[$version])) {
                continue;
            }
            if ($toVersion !== null && strcmp($version, $toVersion) > 0) {
                break;
            }
            echo "Applying $version (up)...\n";
            $this->applyMigration($pdo, $file, $version);
            $this->syncSchemaStateFromVersion($version);
        }
        echo "Migration up abgeschlossen.\n";
    }

    public function down(?string $toVersion = null): void
    {
        $pdo = $this->getPdo();
        $this->ensureMigrationTable($pdo);

        $applied = $this->getAppliedVersions($pdo);

        $downFiles = [];
        foreach ($this->getMigrationFiles('down') as $file) {
            $version = $this->getVersionFromFilename($file);
            if ($version !== null) {
                $downFiles[$version] = $file;
            }
        }

        $toRevert = [];
        foreach (array_reverse($applied) as $version) {
            if ($toVersion !== null && strcmp($version, $toVersion) <= 0) {
                break;
            }
            if (!isset($downFiles[$version])) {
                throw new RuntimeException("Missing down migration for applied version {$version}.");
            }
            $toRevert[] = $version;
        }

        foreach ($toRevert as $version) {
            echo "Reverting $version (down)...\n";
            $this->revertMigration($pdo, $downFiles[$version], $version);
            $this->syncSchemaStateAfterDown($pdo);
        }
        echo "Migration down abgeschlossen.\n";
    }

    // --- Hilfsmethoden ---

    private function loadLatestSchema(): array
    {
        $snapshots = [];
        foreach (glob($this->migrationsPath . '/*_schema.json') ?: [] as $file) {
            if (preg_match('/^(\d{8}_\d{6}|\d{4})_schema\.json$/', basename($file), $m)) {
                $snapshots[$m[1]] = $file;
            }
        }
        if ($snapshots !== []) {
            ksort($snapshots, SORT_STRING);
            return $this->readSchemaFile(end($snapshots));
        }
        if (file_exists($this->schemaStateFile)) {
            return $this->readSchemaFile($this->schemaStateFile);
        }
        throw new RuntimeException("No previous schema found. Run 'init' first.");
    }

    private function readSchemaFile(string $file): array
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException("Cannot read schema snapshot: $file");
        }
        $schema = json_decode($contents, true);
        if (!is_array($schema)) {
            throw new RuntimeException("Invalid schema snapshot: $file");
        }
        return $schema;
    }

    private function generateUniqueVersion(): string
    {
        $timestamp = time();
        while (true) {
            $version = date('Ymd_His', $timestamp);
            if (!file_exists($this->migrationsPath . "/{$version}_migration_up.sql")
                && !file_exists($this->migrationsPath . "/{$version}_migration_down.sql")
                && !file_exists($this->getSchemaSnapshotFile($version))) {
                return $version;
            }
            $timestamp++;
        }
    }

    private function getSchemaSnapshotFile(string $version): string
    {
        return $this->migrationsPath . '/' . $version . '_schema.json';
    }

    private function syncSchemaStateFromVersion(string $version): void
    {
        $snapshot = $this->getSchemaSnapshotFile($version);
        if (!file_exists($snapshot)) {
            return;
        }
        $contents = file_get_contents($snapshot);
        if ($contents === false) {
            throw new RuntimeException("Cannot read schema snapshot: $snapshot");
        }
        $this->writeFile($this->schemaStateFile, $contents);
    }

    private function syncSchemaStateAfterDown(PDO $pdo): void
    {
        $applied = array_reverse($this->getAppliedVersions($pdo));
        foreach ($applied as $version) {
            $snapshot = $this->getSchemaSnapshotFile($version);
            if (file_exists($snapshot)) {
                $contents = file_get_contents($snapshot);
                if ($contents === false) {
                    throw new RuntimeException("Cannot read schema snapshot: $snapshot");
                }
                $this->writeFile($this->schemaStateFile, $contents);
                return;
            }
        }
        if ($applied === [] && file_exists($this->schemaStateFile)) {
            unlink($this->schemaStateFile);
        }
    }

    private function writeFile(string $path, string $content): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create directory: $directory");
        }
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException("Cannot write file: $path");
        }
    }

    private function getPdo(): PDO
    {
        $pdo = new PDO($this->dbDsn, $this->dbUser, $this->dbPass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private function quotedMigrationTable(): string
    {
        return '`' . str_replace('`', '``', $this->migrationTable) . '`';
    }

    private function ensureMigrationTable(PDO $pdo): void
    {
        $table = $this->quotedMigrationTable();
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$table} (
            version VARCHAR(32) PRIMARY KEY,
            applied_at DATETIME NOT NULL
        )");
    }

    private function getAppliedVersions(PDO $pdo): array
    {
        $table = $this->quotedMigrationTable();
        $stmt = $pdo->query("SELECT version FROM {$table} ORDER BY version ASC");
        if ($stmt === false) {
            throw new RuntimeException('Cannot read applied migrations.');
        }
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function getMigrationFiles(string $direction): array
    {
        $files = glob($this->migrationsPath . '/*_' . $direction . '.sql') ?: [];
        $filtered = [];
        foreach ($files as $file) {
            if ($this->getVersionFromFilename($file) !== null) {
                $filtered[] = $file;
            }
        }
        usort($filtered, function ($a, $b) {
            return strcmp(basename($a), basename($b));
        });
        return $filtered;
    }

    private function getVersionFromFilename(string $filename): ?string
    {
        if (preg_match('/^(\d{8}_\d{6}|\d{4})_(?:initial_schema|migration)_(?:up|down)\.sql$/', basename($filename), $m)) {
            return $m[1];
        }
        return null;
    }

    private function supportsTransactionalDdl(): bool
    {
        return $this->dialect === SqlDialect::Sqlite;
    }

    private function applyMigration(PDO $pdo, string $file, string $version): void
    {
        $useTransaction = $this->supportsTransactionalDdl() && !$pdo->inTransaction();
        if ($useTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->applySqlFile($pdo, $file);
            $stmt = $pdo->prepare("INSERT INTO {$this->quotedMigrationTable()} (version, applied_at) VALUES (?, ?)");
            $stmt->execute([$version, date('Y-m-d H:i:s')]);
            if ($useTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($useTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function revertMigration(PDO $pdo, string $file, string $version): void
    {
        $useTransaction = $this->supportsTransactionalDdl() && !$pdo->inTransaction();
        if ($useTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->applySqlFile($pdo, $file);
            $stmt = $pdo->prepare("DELETE FROM {$this->quotedMigrationTable()} WHERE version = ?");
            $stmt->execute([$version]);
            if ($useTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($useTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function applySqlFile(PDO $pdo, string $file): void
    {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Cannot read migration file: $file");
        }
        if (trim($sql) === '') {
            return;
        }
        $result = $pdo->exec($sql);
        if ($result === false) {
            $error = $pdo->errorInfo();
            throw new RuntimeException("Failed to apply migration $file: " . ($error[2] ?? 'unknown error'));
        }
    }
}
