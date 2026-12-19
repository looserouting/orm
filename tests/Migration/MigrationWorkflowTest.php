<?php

use Orm\Migration\Migration;
use PHPUnit\Framework\TestCase;

class MigrationWorkflowTest extends TestCase
{
    private static string $entityDir = '';
    private static string $entityNamespace = 'OrmWorkflowFixture';
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        self::$entityDir = sys_get_temp_dir() . '/orm_workflow_entities_' . uniqid();
        mkdir(self::$entityDir, 0777, true);
        $code = <<<'PHP'
<?php
namespace OrmWorkflowFixture;

use Orm\Entity\BaseEntity;
use Orm\Attribute\Id;
use Orm\Attribute\Column;

class WidgetEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;

    #[Column(unique: true)]
    public string $name = '';
}
PHP;
        file_put_contents(self::$entityDir . '/WidgetEntity.php', $code);
        require_once self::$entityDir . '/WidgetEntity.php';
    }

    public static function tearDownAfterClass(): void
    {
        $file = self::$entityDir . '/WidgetEntity.php';
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir(self::$entityDir)) {
            rmdir(self::$entityDir);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    private function createMigration(): array
    {
        $base = sys_get_temp_dir() . '/orm_workflow_' . uniqid();
        $this->tempDirs[] = $base;
        $migrations = $base . '/migrations';
        $dbFile = $base . '/db.sqlite';
        $migration = new Migration(
            self::$entityNamespace,
            self::$entityDir,
            $migrations,
            $migrations . '/_last_schema.json',
            'sqlite:' . $dbFile,
            null,
            null
        );
        return [$migration, $migrations, $dbFile];
    }

    private function quiet(callable $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $output = ob_get_clean();
        }
        return $output;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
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

    public function testInitUpStatusDownWorkflow()
    {
        [$migration, $migrations, $dbFile] = $this->createMigration();

        $this->quiet(fn() => $migration->init());
        $this->assertFileExists($migrations . '/0001_initial_schema_up.sql');
        $this->assertFileExists($migrations . '/0001_initial_schema_down.sql');
        $this->assertFileExists($migrations . '/0001_schema.json');
        $this->assertFileDoesNotExist($migrations . '/_last_schema.json');

        $this->quiet(fn() => $migration->up());

        $pdo = new PDO('sqlite:' . $dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tableExists = function (string $name) use ($pdo): bool {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$name]);
            return (int)$stmt->fetchColumn() === 1;
        };

        $this->assertTrue($tableExists('widgets'));
        $versions = $pdo->query('SELECT version FROM _migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['0001'], $versions);
        $this->assertFileExists($migrations . '/_last_schema.json');

        $status = $this->quiet(fn() => $migration->status());
        $this->assertStringContainsString('0001 [angewendet]', $status);

        $pdo->exec("INSERT INTO widgets (name) VALUES ('a')");

        $createOutput = $this->quiet(fn() => $migration->create());
        $this->assertStringContainsString('Keine Änderungen', $createOutput);
        $this->assertSame([], glob($migrations . '/*_migration_up.sql') ?: []);

        $this->quiet(fn() => $migration->down());
        $this->assertFalse($tableExists('widgets'));
        $this->assertSame([], $pdo->query('SELECT version FROM _migrations')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertFileDoesNotExist($migrations . '/_last_schema.json');

        $this->quiet(fn() => $migration->up());
        $this->assertTrue($tableExists('widgets'));
    }

    public function testInitRefusesToOverwriteExistingSchema()
    {
        [$migration] = $this->createMigration();
        $this->quiet(fn() => $migration->init());
        $this->quiet(fn() => $migration->up());

        $this->expectException(RuntimeException::class);
        $migration->init();
    }

    public function testDownFailsWhenDownMigrationIsMissing()
    {
        [$migration, $migrations, $dbFile] = $this->createMigration();
        $this->quiet(fn() => $migration->init());
        $this->quiet(fn() => $migration->up());
        unlink($migrations . '/0001_initial_schema_down.sql');

        try {
            $migration->down();
            $this->fail('Expected RuntimeException for missing down migration.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Missing down migration', $e->getMessage());
        }

        $pdo = new PDO('sqlite:' . $dbFile);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute(['widgets']);
        $this->assertSame(1, (int)$stmt->fetchColumn());
    }
}
