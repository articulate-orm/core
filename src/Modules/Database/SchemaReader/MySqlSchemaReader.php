<?php

namespace Articulate\Modules\Database\SchemaReader;

use Articulate\Connection;
use Articulate\Exceptions\DatabaseSchemaException;
use Articulate\Modules\Database\MySqlTypeMapper;
use PDO;
use PDOException;

class MySqlSchemaReader implements DatabaseSchemaReaderInterface {
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @throws DatabaseSchemaException
     */
    private function assertValidTableName(string $tableName): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $tableName)) {
            throw new DatabaseSchemaException("Invalid table name: '{$tableName}'");
        }
    }

    /**
     * @return DatabaseColumn[]
     * @throws DatabaseSchemaException
     */
    public function getTableColumns(string $tableName): array
    {
        $this->assertValidTableName($tableName);
        $result = [];

        try {
            $stmt = $this->connection->executeQuery("SHOW COLUMNS FROM `$tableName`");
            $typeRegistry = new MySqlTypeMapper();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $columnInfo) {
                $result[] = new DatabaseColumn(
                    $columnInfo['Field'],
                    $columnInfo['Type'],
                    $columnInfo['Null'] !== 'NO',
                    $columnInfo['Default'],
                    $typeRegistry,
                    str_contains($columnInfo['Extra'] ?? '', 'auto_increment')
                );
            }
        } catch (PDOException $e) {
            throw new DatabaseSchemaException(
                "Failed to retrieve columns for table '{$tableName}': " . $e->getMessage(),
                0,
                $e
            );
        }

        return $result;
    }

    public function getTables(): array
    {
        $stmt = $this->connection->executeQuery("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name != 'migrations'");

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function getPrimaryKeyColumns(string $tableName): array
    {
        return $this->getTableIndexes($tableName)['PRIMARY']['columns'] ?? [];
    }

    public function getTableIndexes(string $tableName): array
    {
        $this->assertValidTableName($tableName);
        $query = "SHOW INDEXES FROM `$tableName`";

        $statement = $this->connection->executeQuery($query);
        $results = $statement->fetchAll(PDO::FETCH_ASSOC);

        $indexes = [];

        foreach ($results as $row) {
            [$indexName, $columnName, $isUnique] = $this->normalizeIndexRow($row);
            if ($indexName === null || $columnName === null) {
                continue;
            }

            if (!isset($indexes[$indexName])) {
                $indexes[$indexName] = [
                    'columns' => [],
                    'unique' => $isUnique,
                ];
            }
            $indexes[$indexName]['columns'][] = $columnName;
        }

        return $indexes;
    }

    public function getTableForeignKeys(string $tableName): array
    {
        $query = '
            SELECT
                k.constraint_name,
                k.column_name,
                k.referenced_table_name,
                k.referenced_column_name,
                r.delete_rule
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.constraint_schema = k.constraint_schema
              AND r.constraint_name = k.constraint_name
              AND r.table_name = k.table_name
            WHERE k.table_schema = DATABASE()
              AND k.table_name = :table
              AND k.referenced_table_name IS NOT NULL
        ';

        $statement = $this->connection->executeQuery($query, ['table' => $tableName]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $foreignKeys = [];
        foreach ($rows as $row) {
            [$name, $column, $referencedTable, $referencedColumn] = $this->normalizeForeignKeyRow($row);
            if ($name === null || $column === null || $referencedTable === null || $referencedColumn === null) {
                continue;
            }
            if (!isset($foreignKeys[$name])) {
                $foreignKeys[$name] = [
                    'columns' => [],
                    'referencedTable' => $referencedTable,
                    'referencedColumns' => [],
                    'column' => $column,
                    'referencedColumn' => $referencedColumn,
                    'onDelete' => $this->normalizeDeleteRule($row),
                ];
            }
            $foreignKeys[$name]['columns'][] = $column;
            $foreignKeys[$name]['referencedColumns'][] = $referencedColumn;
            $foreignKeys[$name]['column'] = $foreignKeys[$name]['columns'][0];
            $foreignKeys[$name]['referencedColumn'] = $foreignKeys[$name]['referencedColumns'][0];
        }

        return $foreignKeys;
    }

    private function normalizeIndexRow(array $row): array
    {
        $normalized = array_change_key_case($row, CASE_LOWER);
        $indexName = $normalized['index_name'] ?? $normalized['key_name'] ?? null;
        $columnName = $normalized['column_name'] ?? $normalized['column'] ?? $normalized['columnname'] ?? null;
        $isUnique = $this->isUniqueIndex($normalized);

        return [$indexName, $columnName, $isUnique];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function normalizeDeleteRule(array $row): ?string
    {
        $rule = array_change_key_case($row, CASE_LOWER)['delete_rule'] ?? null;

        return $rule === 'NO ACTION' ? null : $rule;
    }

    private function normalizeForeignKeyRow(array $row): array
    {
        $normalized = array_change_key_case($row, CASE_LOWER);
        $name = $normalized['constraint_name'] ?? $normalized['name'] ?? null;
        $column = $normalized['column_name'] ?? $normalized['column'] ?? null;
        $referencedTable = $normalized['referenced_table_name'] ?? $normalized['referencedtable'] ?? null;
        $referencedColumn = $normalized['referenced_column_name'] ?? $normalized['referencedcolumn'] ?? null;

        return [$name, $column, $referencedTable, $referencedColumn];
    }

    private function isUniqueIndex(array $normalized): bool
    {
        if (array_key_exists('non_unique', $normalized)) {
            return !(bool) $normalized['non_unique'];
        }
        if (array_key_exists('unique', $normalized)) {
            return (bool) $normalized['unique'];
        }
        if (array_key_exists('indisunique', $normalized)) {
            return (bool) $normalized['indisunique'];
        }

        return false;
    }
}
