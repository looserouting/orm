<?php
namespace Orm\Migration;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use Orm\Attribute\Column;
use Orm\Entity\BaseEntity;
use Orm\Entity\EntityMetadata;

class EntitySchemaExtractor
{
    private string $entityNamespace;
    private string $entityPath;

    public function __construct(string $entityNamespace, string $entityPath)
    {
        $this->entityNamespace = rtrim($entityNamespace, '\\');
        $this->entityPath = rtrim($entityPath, '/');
    }

    public function extractSchema(): array
    {
        $schema = [];
        foreach ($this->findEntityClasses() as $className) {
            $reflection = new ReflectionClass($className);
            if ($reflection->isAbstract() || !$reflection->isSubclassOf(BaseEntity::class)) {
                continue;
            }

            $tableName = $this->classToTableName($reflection->getShortName());
            $columns = [];
            $primaryKeyProperty = EntityMetadata::getPrimaryKeyProperty($className);

            foreach (EntityMetadata::getMappedProperties($className) as $property) {
                $type = $property->getType();
                $name = EntityMetadata::getColumnName($property);

                $colDef = [
                    'type' => $this->toPhpTypeName($type),
                    'nullable' => $type ? $type->allowsNull() : true,
                    'primary' => false,
                    'unique' => false,
                    'auto_increment' => false,
                ];

                if ($primaryKeyProperty !== null && $primaryKeyProperty->getName() === $property->getName()) {
                    $colDef['primary'] = true;
                    if (EntityMetadata::isAutoIncrementPrimaryKey($property)) {
                        $colDef['auto_increment'] = true;
                        $colDef['nullable'] = false;
                    }
                }

                if (!$colDef['primary'] && $property->hasDefaultValue()) {
                    $default = $property->getDefaultValue();
                    if ($default === null || is_scalar($default)) {
                        $colDef['default'] = $default;
                    }
                }

                // Check for Column attribute
                $colAttr = $property->getAttributes(Column::class);
                if (!empty($colAttr)) {
                    $col = $colAttr[0]->newInstance();
                    if ($col->type) {
                        $colDef['type'] = $col->type;
                    }
                    if ($col->unique) {
                        $colDef['unique'] = true;
                    }
                    if ($col->nullable !== null) {
                        $colDef['nullable'] = $col->nullable;
                    }
                }

                $columns[$name] = $colDef;
            }

            $schema[$tableName] = [
                'columns' => $columns,
            ];
        }
        return $schema;
    }

    private function toPhpTypeName(?\ReflectionType $type): string
    {
        if ($type === null) {
            return 'string';
        }
        if ($type instanceof ReflectionNamedType) {
            return $type->getName();
        }
        if ($type instanceof ReflectionUnionType) {
            $names = [];
            foreach ($type->getTypes() as $inner) {
                if ($inner instanceof ReflectionNamedType && $inner->getName() !== 'null') {
                    $names[] = $inner->getName();
                }
            }
            if (count($names) === 1) {
                return $names[0];
            }
            return 'mixed';
        }
        return 'mixed';
    }

    private function findEntityClasses(): array
    {
        $classes = [];
        if (!is_dir($this->entityPath)) return [];

        $rii = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->entityPath));
        foreach ($rii as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $className = $this->fileToClassName($file->getPathname());
                if (class_exists($className)) {
                    $classes[] = $className;
                }
            }
        }
        return $classes;
    }

    private function fileToClassName(string $filePath): string
    {
        $relativePath = str_replace(realpath($this->entityPath) . '/', '', realpath($filePath));
        $class = str_replace('/', '\\', substr($relativePath, 0, -4));
        return $this->entityNamespace . '\\' . $class;
    }

    private function classToTableName(string $classShortName): string
    {
        $name = preg_replace('/Entity$/', '', $classShortName);
        return strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $name)) . 's';
    }
}
