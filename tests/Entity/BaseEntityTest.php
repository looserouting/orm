<?php

use Orm\Entity\BaseEntity;
use Orm\Attribute\Sensitive;
use Orm\Attribute\Id;
use Orm\Attribute\Column;
use PHPUnit\Framework\TestCase;

class DummyEntity extends BaseEntity
{
    public int $id = 1;
    public string $name = 'foo';

    #[Sensitive]
    protected string $secret = 'xxx';
}

class MappedDummyEntity extends BaseEntity
{
    #[Id]
    public int $id = 0;

    #[Column(name: 'display_name')]
    public string $displayName = '';
}

class UninitializedDummyEntity extends BaseEntity
{
    public string $name;
    public int $count;
}

class FloatDummyEntity extends BaseEntity
{
    public float $price = 0.0;
}

class NonPublicSetterEntity extends BaseEntity
{
    private string $name = '';
    protected string $label = '';

    private function setName(string $value): void
    {
        $this->name = 'private:' . $value;
    }

    protected function setLabel(string $value): void
    {
        $this->label = 'protected:' . $value;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): string
    {
        return $this->label;
    }
}

class PublicSetterEntity extends BaseEntity
{
    private string $name = '';

    public function setName(string $value): void
    {
        $this->name = strtoupper($value);
    }

    public function getName(): string
    {
        return $this->name;
    }
}

class BaseEntityTest extends TestCase
{
    public function testToArrayIgnoresSensitive()
    {
        $entity = new DummyEntity();
        $result = $entity->toArray();
        $this->assertArrayHasKey('id', $result);
        $this->assertArrayHasKey('name', $result);
        $this->assertArrayNotHasKey('secret', $result);
    }

    public function testToPersistenceArrayIncludesSensitive()
    {
        $entity = new DummyEntity();
        $result = $entity->toPersistenceArray();
        $this->assertArrayHasKey('secret', $result);
        $this->assertSame('xxx', $result['secret']);
    }

    public function testFromArrayHydratesSensitive()
    {
        $entity = new DummyEntity();
        $entity->fromArray(['id' => 5, 'name' => 'test', 'secret' => 'hack']);
        $this->assertEquals(5, $entity->id);
        $this->assertEquals('test', $entity->name);
        $this->assertEquals('hack', (fn() => $this->secret)->call($entity));
    }

    public function testFromArrayDoesNotTrimStrings()
    {
        $entity = new DummyEntity();
        $entity->fromArray(['secret' => '  padded  ']);
        $this->assertSame('  padded  ', (fn() => $this->secret)->call($entity));
    }

    public function testFromArraySupportsColumnName()
    {
        $entity = new MappedDummyEntity();
        $entity->fromArray(['display_name' => 'Paolo']);
        $this->assertSame('Paolo', $entity->displayName);
        $this->assertSame(['id' => 0, 'display_name' => 'Paolo'], $entity->toArray());
    }

    public function testToArraySkipsUninitializedProperties()
    {
        $entity = new UninitializedDummyEntity();
        $this->assertSame([], $entity->toArray());
        $this->assertSame([], $entity->toPersistenceArray());

        $entity->name = 'initialized';
        $this->assertSame(['name' => 'initialized'], $entity->toArray());
    }

    public function testFromArrayAcceptsIntForFloatProperty()
    {
        $entity = new FloatDummyEntity();
        $entity->fromArray(['price' => 5]);
        $this->assertSame(5.0, $entity->price);
    }

    public function testFromArrayRejectsNullForNonNullableProperty()
    {
        $entity = new UninitializedDummyEntity();
        $this->expectException(InvalidArgumentException::class);
        $entity->fromArray(['name' => null]);
    }

    public function testFromArrayDoesNotCallNonPublicSetters()
    {
        $entity = new NonPublicSetterEntity();
        $entity->fromArray(['name' => 'alice', 'label' => 'bob']);

        $this->assertSame('alice', $entity->getName());
        $this->assertSame('bob', $entity->getLabel());
    }

    public function testFromArrayStillCallsPublicSetters()
    {
        $entity = new PublicSetterEntity();
        $entity->fromArray(['name' => 'alice']);

        $this->assertSame('ALICE', $entity->getName());
    }
}
