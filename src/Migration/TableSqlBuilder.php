<?php

namespace Orm\Migration;

/**
 * Builds table and column DDL for the supported SQL dialects.
 */
class TableSqlBuilder
{
    public function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function createTable(string $table, array $columns, SqlDialect $dialect): string
    {
        $lines = [];
        $primaryKeys = [];
        $uniqueKeys = [];

        foreach ($columns as $name => $col) {
            $isAutoIncrement = !empty($col['auto_increment']) && $col['auto_increment'] === true;
            $isPrimary = !empty($col['primary']) && $col['primary'] === true;
            $isUnique = !empty($col['unique']) && $col['unique'] === true;

            $lines[] = '  ' . $this->columnDefinition((string)$name, $col, $dialect, includeUnique: false);

            if ($isPrimary && !($dialect === SqlDialect::Sqlite && $isAutoIncrement)) {
                $primaryKeys[] = (string)$name;
            }
            if ($isUnique) {
                $uniqueKeys[] = (string)$name;
            }
        }

        if ($primaryKeys !== []) {
            $quoted = array_map(fn($col) => $this->quoteIdentifier($col), $primaryKeys);
            $lines[] = '  PRIMARY KEY (' . implode(', ', $quoted) . ')';
        }
        foreach ($uniqueKeys as $uniqueCol) {
            $lines[] = '  UNIQUE (' . $this->quoteIdentifier($uniqueCol) . ')';
        }

        return sprintf(
            'CREATE TABLE %s (%s)',
            $this->quoteIdentifier($table),
            "\n" . implode(",\n", $lines) . "\n"
        );
    }

    public function dropTable(string $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->quoteIdentifier($table);
    }

    public function columnDefinition(string $name, array $col, SqlDialect $dialect, bool $includeUnique = true): string
    {
        $type = $this->phpTypeToSql($col['type'] ?? 'string');
        $nullable = ($col['nullable'] ?? true) ? 'NULL' : 'NOT NULL';
        $isAutoIncrement = !empty($col['auto_increment']) && $col['auto_increment'] === true;
        $isUnique = !empty($col['unique']) && $col['unique'] === true;

        if ($dialect === SqlDialect::Sqlite && $isAutoIncrement) {
            $line = $this->quoteIdentifier($name) . ' INTEGER ' . $nullable . ' PRIMARY KEY AUTOINCREMENT';
        } else {
            $line = $this->quoteIdentifier($name) . " {$type} {$nullable}";
            if ($isAutoIncrement) {
                $line .= ' AUTO_INCREMENT';
            }
        }

        if (array_key_exists('default', $col)) {
            $default = $col['default'];
            if ($default === null) {
                $line .= ' DEFAULT NULL';
            } elseif (is_bool($default)) {
                $line .= ' DEFAULT ' . ($default ? '1' : '0');
            } elseif (is_string($default)) {
                $line .= " DEFAULT '" . str_replace("'", "''", $default) . "'";
            } else {
                $line .= " DEFAULT {$default}";
            }
        }

        if ($includeUnique && $isUnique && $dialect === SqlDialect::Mysql) {
            $line .= ' UNIQUE';
        }

        return $line;
    }

    public function phpTypeToSql(string $phpType): string
    {
        return match ($phpType) {
            'int', 'integer' => 'INTEGER',
            'string' => 'VARCHAR(255)',
            'float' => 'REAL',
            'bool', 'boolean' => 'BOOLEAN',
            default => 'TEXT',
        };
    }
}
