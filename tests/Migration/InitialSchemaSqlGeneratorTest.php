<?php

use Orm\Migration\InitialSchemaSqlGenerator;
use Orm\Migration\SqlDialect;
use PHPUnit\Framework\TestCase;

class InitialSchemaSqlGeneratorTest extends TestCase
{
    public function testGenerateReturnsCreateTableString()
    {
        $generator = new InitialSchemaSqlGenerator();
        $schema = [
            'users' => [
                'columns' => [
                    'id' => ['type'=>'int', 'nullable'=>false, 'primary'=>true],
                    'name' => ['type'=>'string', 'nullable'=>false]
                ]
            ]
        ];
        $sql = $generator->generate($schema);
        $this->assertStringContainsString('CREATE TABLE `users`', $sql);
        $this->assertStringContainsString('`id` INTEGER NOT NULL', $sql);
    }

    public function testMysqlDialectUsesAutoIncrement()
    {
        $generator = new InitialSchemaSqlGenerator(SqlDialect::Mysql);
        $schema = [
            'users' => [
                'columns' => [
                    'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
                    'email' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => true],
                ],
            ],
        ];
        $sql = $generator->generate($schema);
        $this->assertStringContainsString('AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('PRIMARY KEY (`id`)', $sql);
        $this->assertStringContainsString('UNIQUE (`email`)', $sql);
        $this->assertStringNotContainsString('MODIFY COLUMN', $sql);
    }

    public function testSqliteDialectExecutesOnSqlite()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $generator = new InitialSchemaSqlGenerator(SqlDialect::Sqlite);
        $schema = [
            'users' => [
                'columns' => [
                    'id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true, 'unique' => false],
                    'email' => ['type' => 'string', 'nullable' => false, 'primary' => false, 'auto_increment' => false, 'unique' => true],
                ],
            ],
        ];
        $sql = $generator->generate($schema);

        $this->assertStringContainsString('PRIMARY KEY AUTOINCREMENT', $sql);
        $this->assertStringNotContainsString('AUTO_INCREMENT', $sql);
        $pdo->exec($sql);

        $pdo->exec("INSERT INTO users (email) VALUES ('a@example.com')");
        $this->assertSame('1', (string)$pdo->query('SELECT id FROM users')->fetchColumn());

        $this->expectException(PDOException::class);
        $pdo->exec("INSERT INTO users (email) VALUES ('a@example.com')");
    }

    public function testSqliteGenerateDownDropsTables()
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $generator = new InitialSchemaSqlGenerator(SqlDialect::Sqlite);
        $schema = [
            'users' => ['columns' => ['id' => ['type' => 'int', 'nullable' => false, 'primary' => true, 'auto_increment' => true]]],
        ];
        $pdo->exec($generator->generate($schema));
        $pdo->exec($generator->generateDown($schema));

        $count = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }
}
