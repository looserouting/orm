<?php

use Orm\Migration\Migration;
use PHPUnit\Framework\TestCase;

abstract class MariaDbTestCase extends TestCase
{
    protected PDO $pdo;
    protected string $dsn;
    protected ?string $dbUser = null;
    protected ?string $dbPassword = null;
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $dsn = getenv('ORM_TEST_MYSQL_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            $this->markTestSkipped(
                'Set ORM_TEST_MYSQL_DSN (optionally ORM_TEST_MYSQL_USER/ORM_TEST_MYSQL_PASSWORD) to run the MariaDB integration suite.'
            );
        }

        $this->dsn = $dsn;
        $user = getenv('ORM_TEST_MYSQL_USER');
        $password = getenv('ORM_TEST_MYSQL_PASSWORD');
        $this->dbUser = is_string($user) && $user !== '' ? $user : null;
        $this->dbPassword = is_string($password) ? $password : null;

        $this->pdo = new PDO($this->dsn, $this->dbUser, $this->dbPassword);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dropTestTables();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->dropTestTables();
        }
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    protected function dropTestTables(): void
    {
        foreach (['integration_users', 'integration_posts', '_migrations', 'custom_migrations'] as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    protected function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    protected function appliedVersions(string $table = '_migrations'): array
    {
        if (!$this->tableExists($table)) {
            return [];
        }
        return $this->pdo->query("SELECT version FROM `{$table}` ORDER BY version")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @return array{0: Migration, 1: string} migration instance and its migrations directory
     */
    protected function createMigration(string $migrationTable = '_migrations'): array
    {
        $base = $this->makeTempDir();
        $migrations = $base . '/migrations';
        $migration = new Migration(
            'Orm\\Tests\\Integration\\Fixtures\\Entity',
            dirname(__DIR__) . '/Fixtures/Entity',
            $migrations,
            $migrations . '/_last_schema.json',
            $this->dsn,
            $this->dbUser,
            $this->dbPassword,
            $migrationTable
        );
        return [$migration, $migrations];
    }

    protected function quiet(callable $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $output = ob_get_clean();
        }
        return (string)$output;
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/orm_integration_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
