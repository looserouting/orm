<?php

class MigrationIntegrationTest extends MariaDbTestCase
{
    public function testInitialMigrationCreatesAllTablesAndRevertsCleanly(): void
    {
        [$migration, $migrations] = $this->createMigration();

        $this->quiet(fn () => $migration->init());

        $upSql = file_get_contents($migrations . '/0001_initial_schema_up.sql');
        $this->assertNotFalse($upSql);
        $this->assertSame(
            2,
            substr_count($upSql, 'CREATE TABLE'),
            'Initial migration should contain multiple statements to exercise PDO::exec().'
        );

        $this->quiet(fn () => $migration->up());

        $this->assertTrue($this->tableExists('integration_users'));
        $this->assertTrue($this->tableExists('integration_posts'));
        $this->assertSame(['0001'], $this->appliedVersions());
        $this->assertFileExists($migrations . '/_last_schema.json');

        $status = $this->quiet(fn () => $migration->status());
        $this->assertStringContainsString('0001 [angewendet]', $status);

        $this->quiet(fn () => $migration->down());

        $this->assertFalse($this->tableExists('integration_users'));
        $this->assertFalse($this->tableExists('integration_posts'));
        $this->assertSame([], $this->appliedVersions());
        $this->assertFileDoesNotExist($migrations . '/_last_schema.json');
    }

    public function testMigrationUsesConfiguredMigrationTable(): void
    {
        [$migration] = $this->createMigration('custom_migrations');

        $this->quiet(fn () => $migration->init());
        $this->quiet(fn () => $migration->up());

        $this->assertTrue($this->tableExists('custom_migrations'));
        $this->assertFalse($this->tableExists('_migrations'));
        $this->assertSame(['0001'], $this->appliedVersions('custom_migrations'));

        $this->quiet(fn () => $migration->down());
        $this->assertFalse($this->tableExists('integration_users'));
        $this->assertSame([], $this->appliedVersions('custom_migrations'));
    }
}
