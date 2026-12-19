<?php

use Orm\Migration\EntitySchemaExtractor;
use PHPUnit\Framework\TestCase;

class EntitySchemaExtractorTest extends TestCase
{
    private static string $fixtureDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$fixtureDir = sys_get_temp_dir() . '/orm_extractor_fixture_' . uniqid();
        mkdir(self::$fixtureDir, 0777, true);
        $code = <<<'PHP'
<?php
namespace OrmExtractorFixture;

use Orm\Entity\BaseEntity;
use Orm\Attribute\Id;
use Orm\Attribute\Column;

class WidgetEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;

    #[Column(unique: true)]
    public string $name = '';

    #[Column(nullable: true)]
    public string $nickname = '';

    public int|string $value = 0;

    public ?float $price = null;

    public static string $cache = '';
}
PHP;
        $legacyCode = <<<'PHP'
<?php
namespace OrmExtractorFixture;

use Orm\Entity\BaseEntity;

class LegacyEntity extends BaseEntity
{
    public int $id = 0;
    public string $label = '';
}
PHP;
        $helperCode = <<<'PHP'
<?php
namespace OrmExtractorFixture;

class Helper
{
    public string $notAColumn = '';
}
PHP;
        $manualCode = <<<'PHP'
<?php
namespace OrmExtractorFixture;

use Orm\Entity\BaseEntity;
use Orm\Attribute\Id;

class ManualEntity extends BaseEntity
{
    #[Id(autoIncrement: false)]
    public int $id = 0;

    public string $code = 'abc';
}
PHP;
        file_put_contents(self::$fixtureDir . '/WidgetEntity.php', $code);
        file_put_contents(self::$fixtureDir . '/LegacyEntity.php', $legacyCode);
        file_put_contents(self::$fixtureDir . '/Helper.php', $helperCode);
        file_put_contents(self::$fixtureDir . '/ManualEntity.php', $manualCode);
        require_once self::$fixtureDir . '/WidgetEntity.php';
        require_once self::$fixtureDir . '/LegacyEntity.php';
        require_once self::$fixtureDir . '/Helper.php';
        require_once self::$fixtureDir . '/ManualEntity.php';
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['WidgetEntity.php', 'LegacyEntity.php', 'Helper.php', 'ManualEntity.php'] as $file) {
            $path = self::$fixtureDir . '/' . $file;
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir(self::$fixtureDir)) {
            rmdir(self::$fixtureDir);
        }
    }

    public function testExtractSchemaReturnsMappedColumns()
    {
        $extractor = new EntitySchemaExtractor('OrmExtractorFixture', self::$fixtureDir);
        $schema = $extractor->extractSchema();

        $this->assertArrayHasKey('widgets', $schema);
        $columns = $schema['widgets']['columns'];

        $this->assertSame('int', $columns['id']['type']);
        $this->assertFalse($columns['id']['nullable']);
        $this->assertTrue($columns['id']['primary']);
        $this->assertTrue($columns['id']['auto_increment']);

        // Column(unique: true) must not silently make a non-nullable field nullable.
        $this->assertSame('string', $columns['name']['type']);
        $this->assertFalse($columns['name']['nullable']);
        $this->assertTrue($columns['name']['unique']);

        $this->assertTrue($columns['nickname']['nullable']);
        $this->assertSame('float', $columns['price']['type']);
        $this->assertTrue($columns['price']['nullable']);

        // Union types must not crash the extractor.
        $this->assertSame('mixed', $columns['value']['type']);

        // Static properties are not mapped columns.
        $this->assertArrayNotHasKey('cache', $columns);

        // PHP default values are extracted for migration SQL.
        $this->assertSame('', $columns['name']['default']);
        $this->assertSame(0, $columns['value']['default']);
        $this->assertArrayHasKey('default', $columns['price']);
        $this->assertNull($columns['price']['default']);

        // Classes that do not extend BaseEntity must not become tables.
        $this->assertArrayNotHasKey('helpers', $schema);

        // Legacy entities without #[Id] fall back to a property named "id" as primary key.
        $this->assertArrayHasKey('legacys', $schema);
        $legacyColumns = $schema['legacys']['columns'];
        $this->assertTrue($legacyColumns['id']['primary']);
        $this->assertTrue($legacyColumns['id']['auto_increment']);
        $this->assertFalse($legacyColumns['id']['nullable']);
        $this->assertFalse($legacyColumns['label']['primary']);

        // Manual integer primary keys can opt out of auto-increment and get defaults.
        $this->assertArrayHasKey('manuals', $schema);
        $manualColumns = $schema['manuals']['columns'];
        $this->assertTrue($manualColumns['id']['primary']);
        $this->assertFalse($manualColumns['id']['auto_increment']);
        $this->assertSame('abc', $manualColumns['code']['default']);
    }
}
