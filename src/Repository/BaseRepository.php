<?php
namespace Orm\Repository;

use PDO;
use PDOStatement;
use Orm\Entity\BaseEntity;
use Orm\Entity\EntityMetadata;
use Orm\Collection\EntityCollection;
use ReflectionClass;
use ReflectionProperty;
use InvalidArgumentException;
use RuntimeException;

abstract class BaseRepository
{
    protected PDO $pdo;
    protected string $tableName;
    protected string $entityClass;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->entityClass = $this->resolveEntityClass();
        if (!class_exists($this->entityClass) || !is_subclass_of($this->entityClass, BaseEntity::class)) {
            throw new RuntimeException("Entity class `{$this->entityClass}` does not exist or does not extend " . BaseEntity::class . '.');
        }
        $this->tableName = $this->resolveTableName();
    }

    protected function resolveEntityClass(): string
    {
        $repoClass = get_class($this);
        $entityClass = str_replace('\\Repository\\', '\\Entity\\', $repoClass);
        return preg_replace('/Repository$/', 'Entity', $entityClass);
    }

    protected function resolveTableName(): string
    {
        $reflection = new ReflectionClass($this->entityClass);
        $entityShort = $reflection->getShortName();
        $entityShort = preg_replace('/Entity$/', '', $entityShort);
        $table = strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $entityShort));
        // Consistently use plural
        return $table . 's';
    }

    protected function getPrimaryKeyProperty(): ?ReflectionProperty
    {
        return EntityMetadata::getPrimaryKeyProperty($this->entityClass);
    }

    protected function getPrimaryKeyName(): string
    {
        $prop = $this->getPrimaryKeyProperty();
        return $prop !== null ? $prop->getName() : 'id';
    }

    protected function getPrimaryKeyColumn(): string
    {
        $prop = $this->getPrimaryKeyProperty();
        if ($prop === null) {
            return 'id';
        }
        return EntityMetadata::getColumnName($prop);
    }

    private function isAutoIncrementPrimaryKey(?ReflectionProperty $prop): bool
    {
        return EntityMetadata::isAutoIncrementPrimaryKey($prop);
    }

    private function castPrimaryKeyValue(ReflectionProperty $prop, string|int $id): mixed
    {
        $typeName = EntityMetadata::getNamedTypeName($prop->getType());
        return match ($typeName) {
            'int' => (int)$id,
            'string' => (string)$id,
            default => $id,
        };
    }

    private function bindValue(PDOStatement $stmt, int $position, mixed $value): void
    {
        $type = match (true) {
            $value === null => PDO::PARAM_NULL,
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
        $stmt->bindValue($position, $value, $type);
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    protected function getEntityColumnMap(): array
    {
        $map = [];
        foreach (EntityMetadata::getMappedProperties($this->entityClass) as $prop) {
            $map[$prop->getName()] = EntityMetadata::getColumnName($prop);
        }
        return $map;
    }

    private function resolveColumnForQuery(string $propertyOrColumn): string
    {
        $map = $this->getEntityColumnMap();
        if (isset($map[$propertyOrColumn])) {
            return $map[$propertyOrColumn];
        }
        if (in_array($propertyOrColumn, $map, true)) {
            return $propertyOrColumn;
        }
        throw new InvalidArgumentException("Unknown property or column `{$propertyOrColumn}` for {$this->entityClass}.");
    }

    private function hydrate(array $row): BaseEntity
    {
        $entity = new $this->entityClass();
        $entity->fromArray($row);
        return $entity;
    }

    public function create(BaseEntity $entity): void
    {
        $data = $entity->toPersistenceArray();
        $pkProperty = $this->getPrimaryKeyProperty();
        $pkColumn = $this->getPrimaryKeyColumn();
        $autoIncrement = $this->isAutoIncrementPrimaryKey($pkProperty);
        $hasExplicitPk = false;

        if ($autoIncrement) {
            if ($pkProperty !== null && $this->hasExplicitPrimaryKeyValue($pkProperty, $pkColumn, $data)) {
                $hasExplicitPk = true;
            } else {
                unset($data[$pkColumn]);
            }
        }

        if ($data === []) {
            throw new InvalidArgumentException('Entity has no data to insert.');
        }

        $columns = array_keys($data);
        $quotedColumns = array_map(fn($col) => $this->quoteIdentifier($col), $columns);
        $placeholders = array_fill(0, count($columns), '?');

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quoteIdentifier($this->tableName),
            implode(', ', $quotedColumns),
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $position = 1;
        foreach ($data as $value) {
            $this->bindValue($stmt, $position++, $value);
        }
        $stmt->execute();

        if ($pkProperty !== null && !$hasExplicitPk && ($autoIncrement || !$pkProperty->isInitialized($entity))) {
            $id = $this->pdo->lastInsertId();
            if ($id !== false && $id !== '') {
                $pkProperty->setValue($entity, $this->castPrimaryKeyValue($pkProperty, $id));
            }
        }
    }

    private function hasExplicitPrimaryKeyValue(
        ReflectionProperty $property,
        string $pkColumn,
        array $data
    ): bool {
        if (!array_key_exists($pkColumn, $data)) {
            return false;
        }
        $value = $data[$pkColumn];
        if ($value === null || $value === 0 || $value === '0' || $value === '') {
            return false;
        }
        if ($property->hasDefaultValue() && $value === $property->getDefaultValue()) {
            return false;
        }
        return true;
    }

    public function findById(mixed $id): ?BaseEntity
    {
        $pk = $this->getPrimaryKeyColumn();
        $sql = sprintf(
            'SELECT * FROM %s WHERE %s = ?',
            $this->quoteIdentifier($this->tableName),
            $this->quoteIdentifier($pk)
        );
        $stmt = $this->pdo->prepare($sql);
        $this->bindValue($stmt, 1, $id);
        $stmt->execute();
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$data) {
            return null;
        }

        return $this->hydrate($data);
    }

    public function update(BaseEntity $entity): void
    {
        $data = $entity->toPersistenceArray();
        $pk = $this->getPrimaryKeyColumn();

        if (!array_key_exists($pk, $data) || $data[$pk] === null) {
            throw new InvalidArgumentException("Entity must have a primary key ($pk) for update.");
        }
        $id = $data[$pk];
        unset($data[$pk]);

        if ($data === []) {
            throw new InvalidArgumentException('Entity has no fields to update.');
        }

        $set = [];
        foreach (array_keys($data) as $col) {
            $set[] = $this->quoteIdentifier($col) . ' = ?';
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = ?',
            $this->quoteIdentifier($this->tableName),
            implode(', ', $set),
            $this->quoteIdentifier($pk)
        );

        $stmt = $this->pdo->prepare($sql);
        $position = 1;
        foreach ($data as $value) {
            $this->bindValue($stmt, $position++, $value);
        }
        $this->bindValue($stmt, $position, $id);
        $stmt->execute();
    }

    public function delete(mixed $id): void
    {
        $pk = $this->getPrimaryKeyColumn();
        $sql = sprintf(
            'DELETE FROM %s WHERE %s = ?',
            $this->quoteIdentifier($this->tableName),
            $this->quoteIdentifier($pk)
        );
        $stmt = $this->pdo->prepare($sql);
        $this->bindValue($stmt, 1, $id);
        $stmt->execute();
    }

    public function findAll(?int $limit = null, ?int $offset = null): EntityCollection
    {
        if ($offset !== null && $limit === null) {
            throw new InvalidArgumentException('A limit is required when an offset is provided.');
        }
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Limit must not be negative.');
        }
        if ($offset !== null && $offset < 0) {
            throw new InvalidArgumentException('Offset must not be negative.');
        }

        $sql = sprintf('SELECT * FROM %s', $this->quoteIdentifier($this->tableName));
        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($offset !== null) {
            $sql .= ' OFFSET ' . $offset;
        }
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            throw new RuntimeException('Failed to execute findAll query.');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $entities = [];
        foreach ($rows as $row) {
            $entities[] = $this->hydrate($row);
        }
        return new EntityCollection($entities);
    }

    public function findOneBy(string $property, mixed $value): ?BaseEntity
    {
        $column = $this->resolveColumnForQuery($property);
        $sql = sprintf(
            'SELECT * FROM %s WHERE %s = ? LIMIT 1',
            $this->quoteIdentifier($this->tableName),
            $this->quoteIdentifier($column)
        );
        $stmt = $this->pdo->prepare($sql);
        $this->bindValue($stmt, 1, $value);
        $stmt->execute();
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$data) {
            return null;
        }

        return $this->hydrate($data);
    }
}
