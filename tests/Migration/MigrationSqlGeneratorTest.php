<?php

use Orm\Migration\MigrationSqlGenerator;
use Orm\Migration\SchemaComparator;
use Orm\Migration\InitialSchemaSqlGenerator;
use Orm\Migration\SqlDialect;
use PHPUnit\Framework\TestCase;

class MigrationSqlGeneratorTest extends TestCase
{
    public function testGenerateCreateTable()
    {
        $gen = new MigrationSqlGenerator();
        $diffs = [[
            'action'=>'create_table',
            'table'=>'users',
            'columns'=>['id'=>['type'=>'int','nullable'=>false,'primary'=>true]]
        ]];
        $sql = $gen->generate($diffs);
        $this->assertStringContainsString('CREATE TABLE', $sql);
    }

    public function testMysqlAlterStatements()
    {
        $diffs = [
            ['action' => 'create_table', 'table' => 'users', 'columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
            ]],
            ['action' => 'add_column', 'table' => 'users', 'column' => 'nickname', 'definition' => ['type' => 'string', 'nullable' => true]],
            ['action' => 'modify_column', 'table' => 'users', 'column' => 'name', 'definition' => ['type' => 'string', 'nullable' => false, 'unique' => true]],
            ['action' => 'drop_column', 'table' => 'users', 'column' => 'legacy'],
        ];
        $sql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs);

        $this->assertStringContainsString('AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('ADD COLUMN `nickname` VARCHAR(255) NULL', $sql);
        $this->assertStringContainsString('MODIFY COLUMN `name` VARCHAR(255) NOT NULL UNIQUE', $sql);
        $this->assertStringContainsString('DROP COLUMN `legacy`', $sql);
    }

    public function testMysqlCreateTableEmitsSingleUniqueConstraint()
    {
        $diffs = [[
            'action' => 'create_table',
            'table' => 'users',
            'columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
                'email' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => true],
            ],
        ]];

        $sql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs);

        $this->assertSame(1, substr_count($sql, 'UNIQUE'));
        $this->assertStringContainsString('UNIQUE (`email`)', $sql);
    }

    public function testMysqlUniqueConstraintChangesUseIndexDdl()
    {
        $oldSchema = ['users' => ['columns' => [
            'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
            'email' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => true],
        ]]];
        $newSchema = $oldSchema;
        $newSchema['users']['columns']['email']['unique'] = false;

        $diffs = (new SchemaComparator())->compare($oldSchema, $newSchema);
        $upSql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs['up']);
        $downSql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs['down']);

        $this->assertStringContainsString('ALTER TABLE `users` DROP INDEX `email`;', $upSql);
        $this->assertStringNotContainsString('MODIFY COLUMN `email`', $upSql);
        $this->assertStringContainsString('ALTER TABLE `users` ADD UNIQUE (`email`);', $downSql);
    }

    public function testMysqlPrimaryKeyChangeUsesConstraintDdl()
    {
        $oldSchema = ['users' => ['columns' => [
            'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
            'code' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => false],
        ]]];
        $newSchema = ['users' => ['columns' => [
            'id' => ['type' => 'int', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => false],
            'code' => ['type' => 'string', 'nullable' => false, 'primary' => true, 'auto_increment' => false, 'unique' => false],
        ]]];

        $diffs = (new SchemaComparator())->compare($oldSchema, $newSchema);
        $upSql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs['up']);
        $downSql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs['down']);

        $this->assertStringContainsString('MODIFY COLUMN `id` INTEGER NOT NULL;', $upSql);
        $this->assertStringContainsString('ALTER TABLE `users` DROP PRIMARY KEY;', $upSql);
        $this->assertStringContainsString('ALTER TABLE `users` ADD PRIMARY KEY (`code`);', $upSql);

        $this->assertStringContainsString('ALTER TABLE `users` DROP PRIMARY KEY;', $downSql);
        $this->assertStringContainsString('ALTER TABLE `users` ADD PRIMARY KEY (`id`);', $downSql);
        $this->assertStringContainsString('MODIFY COLUMN `id` INTEGER NOT NULL AUTO_INCREMENT;', $downSql);
    }

    public function testMysqlAddColumnIncludesDefaultValue()
    {
        $diffs = [[
            'action' => 'add_column',
            'table' => 'users',
            'column' => 'status',
            'definition' => ['type' => 'string', 'nullable' => false, 'default' => 'new'],
        ]];

        $sql = (new MigrationSqlGenerator(SqlDialect::Mysql))->generate($diffs);

        $this->assertStringContainsString("ADD COLUMN `status` VARCHAR(255) NOT NULL DEFAULT 'new'", $sql);
    }

    public function testSqliteAddNonNullableColumnWithDefaultOnPopulatedTable()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $oldSchema = ['users' => ['columns' => [
            'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
            'name' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => false],
        ]]];
        $newSchema = ['users' => ['columns' => [
            'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
            'name' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => false],
            'email' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => false, 'default' => ''],
        ]]];

        $pdo->exec((new InitialSchemaSqlGenerator(SqlDialect::Sqlite))->generate($oldSchema));
        $pdo->exec("INSERT INTO users (name) VALUES ('alice')");

        $diffs = (new SchemaComparator())->compare($oldSchema, $newSchema);
        $pdo->exec((new MigrationSqlGenerator(SqlDialect::Sqlite))->generate($diffs['up']));

        $row = $pdo->query('SELECT name, email FROM users')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('alice', $row['name']);
        $this->assertSame('', $row['email']);
    }

    public function testSqliteModifyRebuildsTableAndPreservesData()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $oldSchema = [
            'users' => ['columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'unique' => false, 'auto_increment' => true],
                'name' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'unique' => false, 'auto_increment' => false],
                'age' => ['type' => 'int', 'nullable' => false, 'primary' => false, 'unique' => false, 'auto_increment' => false],
            ]],
        ];
        $newSchema = [
            'users' => ['columns' => [
                'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'unique' => false, 'auto_increment' => true],
                'name' => ['type' => 'string', 'nullable' => true, 'primary' => false, 'unique' => false, 'auto_increment' => false],
                'age' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'unique' => false, 'auto_increment' => false],
                'nickname' => ['type' => 'string', 'nullable' => true, 'primary' => false, 'unique' => false, 'auto_increment' => false],
            ]],
        ];

        $pdo->exec((new InitialSchemaSqlGenerator(SqlDialect::Sqlite))->generate($oldSchema));
        $pdo->exec("INSERT INTO users (name, age) VALUES ('alice', 30)");

        $comparator = new SchemaComparator();
        $diffs = $comparator->compare($oldSchema, $newSchema);
        $upSql = (new MigrationSqlGenerator(SqlDialect::Sqlite))->generate($diffs['up']);

        $this->assertStringNotContainsString('MODIFY COLUMN', $upSql);
        $this->assertStringNotContainsString('AUTO_INCREMENT', $upSql);
        $pdo->exec($upSql);

        $columns = $this->tableInfo($pdo, 'users');
        $this->assertArrayHasKey('nickname', $columns);
        $this->assertSame(0, (int)$columns['name']['notnull']);
        $this->assertSame('VARCHAR(255)', strtoupper($columns['age']['type']));

        $row = $pdo->query('SELECT id, name, age, nickname FROM users')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('alice', $row['name']);
        $this->assertSame('30', (string)$row['age']);
        $this->assertNull($row['nickname']);

        $downSql = (new MigrationSqlGenerator(SqlDialect::Sqlite))->generate($diffs['down']);
        $pdo->exec($downSql);

        $columns = $this->tableInfo($pdo, 'users');
        $this->assertArrayNotHasKey('nickname', $columns);
        $this->assertSame(1, (int)$columns['name']['notnull']);
        $this->assertSame('INTEGER', strtoupper($columns['age']['type']));

        $row = $pdo->query('SELECT name, age FROM users')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('alice', $row['name']);
        $this->assertSame('30', (string)$row['age']);
    }

    private function tableInfo(PDO $pdo, string $table): array
    {
        $info = [];
        foreach ($pdo->query("PRAGMA table_info('{$table}')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $info[$row['name']] = $row;
        }
        return $info;
    }
}
