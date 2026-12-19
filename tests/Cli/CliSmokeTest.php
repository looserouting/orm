<?php

use PHPUnit\Framework\TestCase;

class CliSmokeTest extends TestCase
{
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    private function script(string $name): string
    {
        return dirname(__DIR__, 2) . '/bin/' . $name;
    }

    private function makeTempProject(array $files = []): string
    {
        $dir = sys_get_temp_dir() . '/orm_cli_' . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;
        foreach ($files as $relative => $contents) {
            $path = $dir . '/' . $relative;
            $parent = dirname($path);
            if (!is_dir($parent)) {
                mkdir($parent, 0777, true);
            }
            file_put_contents($path, $contents);
        }
        return $dir;
    }

    private function runCli(string $script, array $args, string $cwd, array $env = []): array
    {
        $processEnv = getenv();
        if (!is_array($processEnv)) {
            $processEnv = [];
        }
        foreach (array_keys($processEnv) as $key) {
            if (str_starts_with($key, 'ORM_')) {
                unset($processEnv[$key]);
            }
        }
        $processEnv = array_merge($processEnv, $env);

        $command = array_merge([PHP_BINARY, $script], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, $cwd, $processEnv);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [$exitCode, (string)$stdout, (string)$stderr];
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

    private function sqliteTables(string $file): array
    {
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    private function sqliteVersions(string $file, string $table = '_migrations'): array
    {
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo->query("SELECT version FROM `{$table}` ORDER BY version")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testMigrateCliConfigWorkflow(): void
    {
        $project = $this->makeTempProject([
            'orm.config.php' => <<<'PHP'
<?php
return [
    'entity_namespace' => 'CliFixture\Entity',
    'entity_path' => 'entities',
    'migrations_path' => 'migrations',
    'dsn' => 'sqlite:var/app.sqlite',
    'migration_table' => 'custom_migrations',
];
PHP,
            'entities/.keep' => '',
            'var/.keep' => '',
        ]);

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['init'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($project . '/migrations/0001_initial_schema_up.sql');
        $this->assertFileExists($project . '/migrations/0001_initial_schema_down.sql');
        $this->assertFileExists($project . '/migrations/0001_schema.json');
        $this->assertFileDoesNotExist($project . '/migrations/_last_schema.json');

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['create'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('Keine Änderungen', $out);
        $this->assertSame([], glob($project . '/migrations/*_migration_up.sql') ?: []);

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['up'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($project . '/var/app.sqlite');
        $this->assertFileExists($project . '/migrations/_last_schema.json');
        $this->assertSame(['0001'], $this->sqliteVersions($project . '/var/app.sqlite', 'custom_migrations'));

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['status'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('0001 [angewendet]', $out);

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['down'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertSame([], $this->sqliteVersions($project . '/var/app.sqlite', 'custom_migrations'));
        $this->assertFileDoesNotExist($project . '/migrations/_last_schema.json');
    }

    public function testMigrateCliEnvironmentOverridesConfig(): void
    {
        $project = $this->makeTempProject([
            'orm.config.php' => <<<'PHP'
<?php
return [
    'entity_namespace' => 'CliFixture\Entity',
    'entity_path' => 'entities',
    'migrations_path' => 'config_migrations',
    'dsn' => 'sqlite:var/config.sqlite',
    'migration_table' => 'config_migrations_table',
];
PHP,
            'entities/.keep' => '',
            'var/.keep' => '',
        ]);
        $env = [
            'ORM_MIGRATIONS_PATH' => 'env_migrations',
            'ORM_DSN' => 'sqlite:var/env.sqlite',
            'ORM_MIGRATION_TABLE' => 'env_migrations_table',
        ];

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['init'], $project, $env);
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($project . '/env_migrations/0001_initial_schema_up.sql');
        $this->assertDirectoryDoesNotExist($project . '/config_migrations');

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['up'], $project, $env);
        $this->assertSame(0, $code, $out . $err);
        $this->assertFileExists($project . '/var/env.sqlite');
        $this->assertFileDoesNotExist($project . '/var/config.sqlite');
        $this->assertSame(['0001'], $this->sqliteVersions($project . '/var/env.sqlite', 'env_migrations_table'));
    }

    public function testMigrateCliSupportsUpAndDownToVersion(): void
    {
        $project = $this->makeTempProject([
            'orm.config.php' => <<<'PHP'
<?php
return [
    'entity_namespace' => 'CliFixture\Entity',
    'entity_path' => 'entities',
    'migrations_path' => 'migrations',
    'dsn' => 'sqlite:var/app.sqlite',
];
PHP,
            'entities/.keep' => '',
            'var/.keep' => '',
            'migrations/0001_initial_schema_up.sql' => "CREATE TABLE alpha (id INTEGER PRIMARY KEY);\n",
            'migrations/0001_initial_schema_down.sql' => "DROP TABLE IF EXISTS alpha;\n",
            'migrations/20260101_000000_migration_up.sql' => "CREATE TABLE beta (id INTEGER PRIMARY KEY);\n",
            'migrations/20260101_000000_migration_down.sql' => "DROP TABLE IF EXISTS beta;\n",
        ]);
        $dbFile = $project . '/var/app.sqlite';

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['up', '--to=0001'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertContains('alpha', $this->sqliteTables($dbFile));
        $this->assertNotContains('beta', $this->sqliteTables($dbFile));
        $this->assertSame(['0001'], $this->sqliteVersions($dbFile));

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['status'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('0001 [angewendet]', $out);
        $this->assertStringContainsString('20260101_000000 [ausstehend]', $out);

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['up', '--to=20260101_000000'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertContains('beta', $this->sqliteTables($dbFile));
        $this->assertSame(['0001', '20260101_000000'], $this->sqliteVersions($dbFile));

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['down', '--to=0001'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertContains('alpha', $this->sqliteTables($dbFile));
        $this->assertNotContains('beta', $this->sqliteTables($dbFile));
        $this->assertSame(['0001'], $this->sqliteVersions($dbFile));

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['down'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertNotContains('alpha', $this->sqliteTables($dbFile));
        $this->assertSame([], $this->sqliteVersions($dbFile));
    }

    public function testMigrateCliRejectsInvalidCommand(): void
    {
        $project = $this->makeTempProject();

        [$code, $out, $err] = $this->runCli($this->script('migrate.php'), ['bogus'], $project);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage:', $out . $err);
    }

    public function testCreateCliGeneratesAndPreservesFiles(): void
    {
        $project = $this->makeTempProject([
            'composer.json' => json_encode([
                'autoload' => [
                    'psr-4' => ['App\\' => 'src/'],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]);

        [$code, $out, $err] = $this->runCli($this->script('create.php'), ['entity', 'blog'], $project);
        $this->assertSame(0, $code, $out . $err);

        $entityFile = $project . '/src/Entity/BlogEntity.php';
        $repositoryFile = $project . '/src/Repository/BlogRepository.php';
        $this->assertFileExists($entityFile);
        $this->assertFileExists($repositoryFile);

        $entity = file_get_contents($entityFile);
        $repository = file_get_contents($repositoryFile);
        $this->assertStringContainsString('namespace App\\Entity;', $entity);
        $this->assertStringContainsString('class BlogEntity extends BaseEntity', $entity);
        $this->assertStringContainsString('namespace App\\Repository;', $repository);
        $this->assertStringContainsString('class BlogRepository extends BaseRepository', $repository);

        file_put_contents($entityFile, 'keep-me');
        [$code, $out, $err] = $this->runCli($this->script('create.php'), ['entity', 'blog'], $project);
        $this->assertSame(0, $code, $out . $err);
        $this->assertStringContainsString('existiert bereits', $out);
        $this->assertSame('keep-me', file_get_contents($entityFile));
    }

    public function testCreateCliRequiresComposerJsonAndValidUsage(): void
    {
        $project = $this->makeTempProject();

        [$code, $out, $err] = $this->runCli($this->script('create.php'), ['entity', 'blog'], $project);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('composer.json', $out . $err);

        [$code, $out, $err] = $this->runCli($this->script('create.php'), [], $project);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage:', $out . $err);
    }
}
