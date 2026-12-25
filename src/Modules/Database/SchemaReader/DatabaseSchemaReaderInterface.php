<?php

namespace Articulate\Modules\Database\SchemaReader;

interface DatabaseSchemaReaderInterface {
    /**
     * @return DatabaseColumn[]
     */
    public function getTableColumns(string $tableName): array;

    public function getTables(): array;

    /**
     * @return string[]
     */
    public function getPrimaryKeyColumns(string $tableName): array;

    public function getTableIndexes(string $tableName): array;

    public function getTableForeignKeys(string $tableName): array;
}
