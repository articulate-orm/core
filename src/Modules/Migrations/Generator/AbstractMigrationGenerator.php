<?php

namespace Articulate\Modules\Migrations\Generator;

use Articulate\Modules\Database\SchemaComparator\Models\CompareResult;
use Articulate\Modules\Database\SchemaComparator\Models\ForeignKeyCompareResult;
use Articulate\Modules\Database\SchemaComparator\Models\IndexCompareResult;
use Articulate\Modules\Database\SchemaComparator\Models\PropertiesData;
use Articulate\Modules\Database\SchemaComparator\Models\TableCompareResult;
use Articulate\Utils\TypeRegistry;

abstract class AbstractMigrationGenerator {
    public function __construct(
        protected readonly TypeRegistry $typeRegistry
    ) {
    }

    /**
     * @return string[]
     */
    public function generate(TableCompareResult $compareResult): array
    {
        if ($compareResult->operation === CompareResult::OPERATION_DELETE) {
            return [$this->generateDropTable($compareResult->name)];
        }

        if ($compareResult->operation === CompareResult::OPERATION_CREATE) {
            return array_values(array_filter([$this->generateCreateTable($compareResult)]));
        }

        return array_values(array_filter([$this->generateAlterTable($compareResult)]));
    }

    /**
     * @return string[]
     */
    public function rollback(TableCompareResult $compareResult): array
    {
        if ($compareResult->operation === TableCompareResult::OPERATION_CREATE) {
            return [$this->generateDropTable($compareResult->name)];
        }

        if ($compareResult->operation === TableCompareResult::OPERATION_DELETE) {
            return array_values(array_filter([$this->generateCreateTableFromRollback($compareResult)]));
        }

        return array_values(array_filter([$this->generateAlterTableRollback($compareResult)]));
    }

    abstract protected function generateDropTable(string $tableName): string;

    abstract protected function generateCreateTable(TableCompareResult $compareResult): string;

    abstract protected function generateAlterTable(TableCompareResult $compareResult): string;

    abstract protected function generateAlterTableRollback(TableCompareResult $compareResult): string;

    abstract protected function generateCreateTableFromRollback(TableCompareResult $compareResult): string;

    protected function columnDefinition(string $name, PropertiesData $column): string
    {
        $quote = $this->getIdentifierQuote();
        $parts = [];
        $parts[] = $quote . $name . $quote;
        $parts[] = $this->mapTypeLength($column);

        // Handle primary key generation strategies
        if ($column->isPrimaryKey && $column->generatorType) {
            $parts[] = $this->getPrimaryKeyGenerationSql($column->generatorType, $column->sequence);
        } elseif ($column->isAutoIncrement) {
            $parts[] = $this->getAutoIncrementSql();
        }

        if (!$column->isNullable) {
            $parts[] = 'NOT NULL';
        }
        if ($column->defaultValue !== null) {
            $parts[] = 'DEFAULT ' . $this->formatDefaultValue($column->defaultValue);
        }

        return implode(' ', $parts);
    }

    protected function formatDefaultValue(string $defaultValue): string
    {
        if (preg_match('/^(CURRENT_TIMESTAMP(\(\d\))?|now\(\))$/i', $defaultValue)) {
            return $defaultValue;
        }

        return "'" . str_replace("'", "''", $defaultValue) . "'";
    }

    protected function foreignKeyDefinition(ForeignKeyCompareResult $foreignKey, bool $withAdd = true): string
    {
        $quote = $this->getIdentifierQuote();
        $template = $this->getForeignKeyKeyword() . ' ' . $quote . '%s' . $quote . ' FOREIGN KEY (' . $quote . '%s' . $quote . ') REFERENCES ' . $quote . '%s' . $quote . '(' . $quote . '%s' . $quote . ')';
        if ($withAdd) {
            $template = 'ADD ' . $template;
        }
        if ($foreignKey->onDelete !== null) {
            $template .= ' ON DELETE ' . strtoupper($foreignKey->onDelete);
        }

        return sprintf(
            $template,
            $foreignKey->name,
            $foreignKey->column,
            $foreignKey->referencedTable,
            $foreignKey->referencedColumn,
        );
    }

    protected function generateIndexSql(IndexCompareResult $index, string $tableName, bool $withAdd = true): string
    {
        $quote = $this->getIdentifierQuote();
        $indexType = $index->isUnique ? 'UNIQUE ' : '';
        $columns = implode(', ', array_map(fn ($col) => $quote . $col . $quote, $index->columns));

        $addPrefix = $withAdd ? 'ADD ' : '';

        $concurrentPrefix = $index->isConcurrent ? $this->getConcurrentIndexPrefix() : '';

        return sprintf(
            '%s%s%sINDEX %s%s%s (%s)',
            $addPrefix,
            $concurrentPrefix,
            $indexType,
            $quote,
            $index->name,
            $quote,
            $columns
        );
    }

    /**
     * Get the concurrent index creation prefix for this database.
     * Override in specific database generators if supported.
     */
    protected function getConcurrentIndexPrefix(): string
    {
        return '';
    }

    protected function mapTypeLength(?PropertiesData $propertyData): string
    {
        if (!$propertyData->type) {
            return 'TEXT'; // fallback for unknown types
        }

        if ($propertyData->databaseType !== null) {
            return $propertyData->databaseType;
        }

        $dbType = $this->typeRegistry->getDatabaseType($propertyData->type);

        // Handle string types with length
        if ($propertyData->type === 'string' && $propertyData->length) {
            return 'VARCHAR(' . $propertyData->length . ')';
        }

        return $dbType;
    }

    abstract protected function getForeignKeyKeyword(): string;

    abstract protected function getDropForeignKeySyntax(string $constraintName): string;

    abstract protected function getDropIndexSyntax(string $indexName): string;

    abstract protected function getModifyColumnSyntax(string $columnName, PropertiesData $column): string;

    abstract protected function getPrimaryKeyGenerationSql(string $generatorType, ?string $sequence = null): string;

    abstract protected function getAutoIncrementSql(): string;

    abstract protected function getIdentifierQuote(): string;
}
