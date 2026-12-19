<?php

namespace Orm\Entity;

use Orm\Attribute\Column;
use Orm\Attribute\Id;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * Shared reflection helpers for entity metadata used by repositories and migrations.
 */
final class EntityMetadata
{
    /**
     * Returns all mapped properties of an entity (including private ones, excluding ORM internals and statics).
     *
     * @return ReflectionProperty[]
     */
    public static function getMappedProperties(string $entityClass): array
    {
        $reflection = new ReflectionClass($entityClass);
        $properties = [];
        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if ($property->getDeclaringClass()->getName() === BaseEntity::class) {
                continue;
            }
            $properties[] = $property;
        }
        return $properties;
    }

    /**
     * Resolves the primary key property: a property with #[Id] wins, otherwise a property named "id".
     */
    public static function getPrimaryKeyProperty(string $entityClass): ?ReflectionProperty
    {
        $fallback = null;
        foreach (self::getMappedProperties($entityClass) as $property) {
            if ($property->getAttributes(Id::class) !== []) {
                return $property;
            }
            if ($property->getName() === 'id' && $fallback === null) {
                $fallback = $property;
            }
        }
        return $fallback;
    }

    /**
     * Returns the database column name for a property (respecting #[Column(name: ...)]).
     */
    public static function getColumnName(ReflectionProperty $property): string
    {
        $column = $property->getName();
        $colAttr = $property->getAttributes(Column::class);
        if ($colAttr !== []) {
            $col = $colAttr[0]->newInstance();
            if ($col->name) {
                $column = $col->name;
            }
        }
        return $column;
    }

    /**
     * Returns the named PHP type of a property, ignoring null in union types.
     */
    public static function getNamedTypeName(?ReflectionType $type): ?string
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $inner) {
                if ($inner instanceof ReflectionNamedType && $inner->getName() !== 'null') {
                    return $inner->getName();
                }
            }
        }
        return null;
    }

    /**
     * Determines whether the given primary key property is auto-incremented by the database.
     */
    public static function isAutoIncrementPrimaryKey(?ReflectionProperty $property): bool
    {
        if ($property === null) {
            return true;
        }
        $colAttr = $property->getAttributes(Column::class);
        if ($colAttr !== []) {
            $col = $colAttr[0]->newInstance();
            if ($col->autoIncrement !== null) {
                return $col->autoIncrement;
            }
        }
        $idAttr = $property->getAttributes(Id::class);
        if ($idAttr !== []) {
            $id = $idAttr[0]->newInstance();
            if ($id->autoIncrement !== null) {
                return $id->autoIncrement;
            }
        }
        if (self::getNamedTypeName($property->getType()) !== 'int') {
            return false;
        }
        if ($idAttr !== []) {
            return true;
        }
        return $property->getName() === 'id';
    }
}
