<?php
namespace Orm\Migration;

class MigrationSqlGenerator
{
    public function __construct(private ?SqlDialect $dialect = null) {}

    /**
     * @param array $diffs
     * @return string SQL
     */
    public function generate(array $diffs): string
    {
        $dialect = $this->dialect ?? SqlDialect::Mysql;
        $builder = new TableSqlBuilder();

        if ($dialect === SqlDialect::Sqlite) {
            return $this->generateSqlite($diffs, $builder);
        }

        return $this->generateMysql($diffs, $builder, $dialect);
    }

    private function generateMysql(array $diffs, TableSqlBuilder $builder, SqlDialect $dialect): string
    {
        $sql = '';
        $tableAlters = [];

        foreach ($diffs as $diff) {
            switch ($diff['action']) {
                case 'create_table':
                    $sql .= $builder->createTable((string)$diff['table'], $diff['columns'], $dialect) . ";\n";
                    break;
                case 'drop_table':
                    $sql .= $builder->dropTable((string)$diff['table']) . ";\n";
                    break;
                case 'add_column':
                case 'drop_column':
                case 'modify_column':
                    $tableAlters[(string)$diff['table']][] = $diff;
                    break;
            }
        }

        foreach ($tableAlters as $table => $alters) {
            $sql .= $this->generateMysqlTableAlters((string)$table, $alters, $builder, $dialect);
        }
        return $sql;
    }

    /**
     * Generates MySQL ALTER statements for one table. When the diffs contain the
     * old/new table states, primary key and unique index changes are emitted as
     * real constraint DDL instead of relying on MODIFY COLUMN.
     */
    private function generateMysqlTableAlters(string $table, array $diffs, TableSqlBuilder $builder, SqlDialect $dialect): string
    {
        $oldColumns = null;
        $newColumns = null;
        foreach ($diffs as $diff) {
            if (isset($diff['old_columns'], $diff['new_columns'])
                && is_array($diff['old_columns']) && is_array($diff['new_columns'])) {
                $oldColumns = $diff['old_columns'];
                $newColumns = $diff['new_columns'];
                break;
            }
        }

        if ($oldColumns === null || $newColumns === null) {
            return $this->generateMysqlLegacyAlters($table, $diffs, $builder, $dialect);
        }

        $quotedTable = $builder->quoteIdentifier($table);
        $sql = '';

        $oldUnique = $this->columnsWithFlag($oldColumns, 'unique');
        $newUnique = $this->columnsWithFlag($newColumns, 'unique');
        $oldPrimary = $this->columnsWithFlag($oldColumns, 'primary');
        $newPrimary = $this->columnsWithFlag($newColumns, 'primary');
        $primaryChanged = $oldPrimary !== $newPrimary;

        foreach (array_diff($oldUnique, $newUnique) as $column) {
            $sql .= "ALTER TABLE {$quotedTable} DROP INDEX " . $builder->quoteIdentifier((string)$column) . ";\n";
        }

        $dropColumns = [];
        $addColumns = [];
        $postAutoModifies = [];

        foreach ($diffs as $diff) {
            $column = (string)$diff['column'];
            if ($diff['action'] === 'modify_column') {
                $oldDef = $oldColumns[$column] ?? null;
                $newDef = $diff['definition'] ?? ($newColumns[$column] ?? null);
                if ($oldDef === null || $newDef === null) {
                    if ($newDef !== null) {
                        $sql .= $this->mysqlModifyColumnStatement($quotedTable, $column, $newDef, $builder, $dialect);
                    }
                    continue;
                }

                $oldIsAuto = !empty($oldDef['auto_increment']);
                $newIsAuto = !empty($newDef['auto_increment']);
                if ($newIsAuto && !$oldIsAuto) {
                    // Apply non-auto column changes first; enable AUTO_INCREMENT after the key exists.
                    $preDef = $newDef;
                    $preDef['auto_increment'] = false;
                    if ($this->mysqlColumnChanged($column, $oldDef, $preDef, $builder, $dialect)) {
                        $sql .= $this->mysqlModifyColumnStatement($quotedTable, $column, $preDef, $builder, $dialect);
                    }
                    $postAutoModifies[$column] = $newDef;
                } elseif ($this->mysqlColumnChanged($column, $oldDef, $newDef, $builder, $dialect)) {
                    $sql .= $this->mysqlModifyColumnStatement($quotedTable, $column, $newDef, $builder, $dialect);
                }
            } elseif ($diff['action'] === 'drop_column') {
                if (!empty($oldColumns[$column]['auto_increment'])) {
                    // MySQL requires removing AUTO_INCREMENT before the key/column can be removed.
                    $preDef = $oldColumns[$column];
                    $preDef['auto_increment'] = false;
                    $sql .= $this->mysqlModifyColumnStatement($quotedTable, $column, $preDef, $builder, $dialect);
                }
                $dropColumns[] = $column;
            } elseif ($diff['action'] === 'add_column') {
                $newDef = $diff['definition'] ?? ($newColumns[$column] ?? null);
                if ($newDef !== null) {
                    $addColumns[] = [$column, $newDef];
                }
            }
        }

        foreach ($addColumns as [$column, $newDef]) {
            $addDef = $newDef;
            if (!empty($newDef['auto_increment'])) {
                $addDef['auto_increment'] = false;
                $postAutoModifies[$column] = $newDef;
            }
            $sql .= "ALTER TABLE {$quotedTable} ADD COLUMN "
                . $builder->columnDefinition($column, $addDef, $dialect, includeUnique: false)
                . ";\n";
        }

        if ($primaryChanged && $oldPrimary !== []) {
            $sql .= "ALTER TABLE {$quotedTable} DROP PRIMARY KEY;\n";
        }

        foreach ($dropColumns as $column) {
            $sql .= "ALTER TABLE {$quotedTable} DROP COLUMN " . $builder->quoteIdentifier($column) . ";\n";
        }

        if ($primaryChanged && $newPrimary !== []) {
            $quotedPrimary = array_map(
                fn($column) => $builder->quoteIdentifier((string)$column),
                $newPrimary
            );
            $sql .= "ALTER TABLE {$quotedTable} ADD PRIMARY KEY (" . implode(', ', $quotedPrimary) . ");\n";
        }

        foreach ($postAutoModifies as $column => $def) {
            $sql .= $this->mysqlModifyColumnStatement($quotedTable, (string)$column, $def, $builder, $dialect);
        }

        foreach (array_diff($newUnique, $oldUnique) as $column) {
            $sql .= "ALTER TABLE {$quotedTable} ADD UNIQUE (" . $builder->quoteIdentifier((string)$column) . ");\n";
        }

        return $sql;
    }

    /**
     * Fallback used when diffs do not carry full old/new column states.
     */
    private function generateMysqlLegacyAlters(string $table, array $diffs, TableSqlBuilder $builder, SqlDialect $dialect): string
    {
        $quotedTable = $builder->quoteIdentifier($table);
        $sql = '';
        foreach ($diffs as $diff) {
            switch ($diff['action']) {
                case 'add_column':
                    $sql .= "ALTER TABLE {$quotedTable} ADD COLUMN "
                        . $builder->columnDefinition((string)$diff['column'], $diff['definition'], $dialect)
                        . ";\n";
                    break;
                case 'drop_column':
                    $sql .= "ALTER TABLE {$quotedTable} DROP COLUMN "
                        . $builder->quoteIdentifier((string)$diff['column'])
                        . ";\n";
                    break;
                case 'modify_column':
                    $sql .= "ALTER TABLE {$quotedTable} MODIFY COLUMN "
                        . $builder->columnDefinition((string)$diff['column'], $diff['definition'], $dialect)
                        . ";\n";
                    break;
            }
        }
        return $sql;
    }

    private function columnsWithFlag(array $columns, string $flag): array
    {
        $result = [];
        foreach ($columns as $name => $definition) {
            if (!empty($definition[$flag]) && $definition[$flag] === true) {
                $result[] = (string)$name;
            }
        }
        return $result;
    }

    private function mysqlColumnChanged(
        string $column,
        array $oldDef,
        array $newDef,
        TableSqlBuilder $builder,
        SqlDialect $dialect
    ): bool {
        return $builder->columnDefinition($column, $oldDef, $dialect, includeUnique: false)
            !== $builder->columnDefinition($column, $newDef, $dialect, includeUnique: false);
    }

    private function mysqlModifyColumnStatement(
        string $quotedTable,
        string $column,
        array $definition,
        TableSqlBuilder $builder,
        SqlDialect $dialect
    ): string {
        return "ALTER TABLE {$quotedTable} MODIFY COLUMN "
            . $builder->columnDefinition($column, $definition, $dialect, includeUnique: false)
            . ";\n";
    }

    /**
     * SQLite cannot MODIFY COLUMN and has restrictions on ALTER TABLE. All column
     * changes for a table are therefore applied by rebuilding that table once.
     */
    private function generateSqlite(array $diffs, TableSqlBuilder $builder): string
    {
        $sql = '';
        $rebuilds = [];

        foreach ($diffs as $diff) {
            switch ($diff['action']) {
                case 'create_table':
                    $sql .= $builder->createTable((string)$diff['table'], $diff['columns'], SqlDialect::Sqlite) . ";\n";
                    break;
                case 'drop_table':
                    $sql .= $builder->dropTable((string)$diff['table']) . ";\n";
                    break;
                case 'add_column':
                case 'drop_column':
                case 'modify_column':
                    if (!isset($diff['old_columns'], $diff['new_columns'])) {
                        throw new \InvalidArgumentException(
                            "SQLite column changes require 'old_columns' and 'new_columns' in the diff."
                        );
                    }
                    $table = (string)$diff['table'];
                    $rebuilds[$table] ??= [
                        'old' => $diff['old_columns'],
                        'new' => $diff['new_columns'],
                    ];
                    break;
            }
        }

        foreach ($rebuilds as $table => $change) {
            $sql .= $this->rebuildSqliteTable((string)$table, $change['old'], $change['new'], $builder);
        }

        return $sql;
    }

    private function rebuildSqliteTable(string $table, array $oldColumns, array $newColumns, TableSqlBuilder $builder): string
    {
        $tempTable = '__orm_tmp_' . $table;
        $quotedTable = $builder->quoteIdentifier($table);
        $quotedTemp = $builder->quoteIdentifier($tempTable);

        $lines = [];
        $lines[] = 'DROP TABLE IF EXISTS ' . $quotedTemp . ';';
        $lines[] = $builder->createTable($tempTable, $newColumns, SqlDialect::Sqlite) . ';';

        $commonColumns = [];
        foreach (array_keys($newColumns) as $column) {
            if (array_key_exists($column, $oldColumns)) {
                $commonColumns[] = $builder->quoteIdentifier((string)$column);
            }
        }
        if ($commonColumns !== []) {
            $columnList = implode(', ', $commonColumns);
            $lines[] = "INSERT INTO {$quotedTemp} ({$columnList}) SELECT {$columnList} FROM {$quotedTable};";
        }

        $lines[] = 'DROP TABLE ' . $quotedTable . ';';
        $lines[] = "ALTER TABLE {$quotedTemp} RENAME TO {$quotedTable};";

        return implode("\n", $lines) . "\n";
    }
}
