<?php
namespace Orm\Entity;

use Orm\Attribute\Sensitive;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use ReflectionProperty;
use ReflectionNamedType;
use ReflectionUnionType;
use InvalidArgumentException;

abstract class BaseEntity implements EntityInterface
{
    private ?ReflectionObject $reflectionObject = null;
    private ?ReflectionClass $reflectionClass = null;

    private static array $propertiesCache = [];
    private static array $columnMapCache = [];

    protected function getReflectionClass(): ReflectionClass
    {
        return $this->reflectionClass ??= new ReflectionClass($this);
    }

    protected function getReflectionObject(): ReflectionObject
    {
        return $this->reflectionObject ??= new ReflectionObject($this);
    }

    /**
     * Returns all relevant properties of the entity (including private ones).
     *
     * @return ReflectionProperty[]
     */
    protected function getMappedProperties(): array
    {
        $class = static::class;
        if (!isset(self::$propertiesCache[$class])) {
            $refObject = $this->getReflectionObject();
            $props = [];
            foreach ($refObject->getProperties() as $property) {
                // Skip internal ORM properties and static properties
                if ($property->isStatic()) {
                    continue;
                }
                if ($property->getDeclaringClass()->getName() === self::class) {
                    continue;
                }
                $props[] = $property;
            }
            self::$propertiesCache[$class] = $props;
        }
        return self::$propertiesCache[$class];
    }

    /**
     * Returns the mapping of entity property names to database column names.
     *
     * @return array<string, string>
     */
    final public function getColumnMap(): array
    {
        $class = static::class;
        if (!isset(self::$columnMapCache[$class])) {
            $map = [];
            foreach ($this->getMappedProperties() as $property) {
                $map[$property->getName()] = EntityMetadata::getColumnName($property);
            }
            self::$columnMapCache[$class] = $map;
        }
        return self::$columnMapCache[$class];
    }

    /**
     * Converts the entity to an associative array suitable for public serialization.
     * Sensitive properties are excluded.
     */
    final public function toArray(): array
    {
        return $this->buildArray(includeSensitive: false);
    }

    /**
     * Converts the entity to an associative array including sensitive properties,
     * keyed by database column name. Intended for persistence, not serialization.
     */
    final public function toPersistenceArray(): array
    {
        return $this->buildArray(includeSensitive: true);
    }

    private function buildArray(bool $includeSensitive): array
    {
        $array = [];
        $columns = $this->getColumnMap();
        foreach ($this->getMappedProperties() as $property) {
            if (!$includeSensitive && $property->getAttributes(Sensitive::class)) {
                continue;
            }
            if (!$property->isInitialized($this)) {
                continue;
            }
            $array[$columns[$property->getName()]] = $property->getValue($this);
        }
        return $array;
    }

    /**
     * Maps an array (keyed by column name) to the entity properties.
     */
    final public function fromArray(array $data): void
    {
        $columnMap = array_flip($this->getColumnMap());
        $properties = [];
        foreach ($this->getMappedProperties() as $property) {
            $properties[$property->getName()] = $property;
        }

        foreach ($data as $name => $value) {
            if (!isset($columnMap[$name])) {
                continue;
            }

            $property = $properties[$columnMap[$name]];
            $type = $property->getType();

            if ($value === null) {
                if ($type !== null && !$type->allowsNull()) {
                    throw new InvalidArgumentException("Property `{$property->getName()}` (mapped from `$name`) is not nullable.");
                }
            } elseif ($type !== null && !$this->isValidType($type, $value)) {
                throw new InvalidArgumentException("Property `{$property->getName()}` (mapped from `$name`) expects {$type}, " . gettype($value) . " given.");
            }

            $setter = 'set' . ucfirst($property->getName());
            if (method_exists($this, $setter)) {
                $setterMethod = new ReflectionMethod($this, $setter);
                if ($setterMethod->isPublic() && !$setterMethod->isStatic()) {
                    $this->$setter($value);
                    continue;
                }
            }
            $property->setValue($this, $value);
        }
    }

    private function isValidType(\ReflectionType $type, $value): bool
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $unionType) {
                if ($this->isValidType($unionType, $value)) {
                    return true;
                }
            }
            return false;
        }
        if ($type instanceof ReflectionNamedType) {
            $typeName = $type->getName();
            if ($type->isBuiltin()) {
                return match ($typeName) {
                    'int' => is_int($value) || (is_string($value) && is_numeric($value) && (int)$value == $value),
                    'string' => is_string($value),
                    'float' => is_float($value) || is_int($value) || (is_string($value) && is_numeric($value)),
                    'bool' => is_bool($value) || $value === 0 || $value === 1 || $value === '0' || $value === '1',
                    'array' => is_array($value),
                    'null' => is_null($value),
                    default => true,
                };
            } else {
                return $value instanceof $typeName;
            }
        }
        return true;
    }
}
