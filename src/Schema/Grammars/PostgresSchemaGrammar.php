<?php

namespace Luany\Database\Schema\Grammars;

use Luany\Database\Schema\Blueprint;
use Luany\Database\Schema\ColumnDefinition;
use Luany\Database\Schema\ForeignKeyDefinition;

final class PostgresSchemaGrammar extends SchemaGrammar
{
    protected function type(ColumnDefinition $column): string
    {
        $o = $column->options;

        return match ($column->type) {
            'string', 'enum' => 'VARCHAR(' . (int) ($o['length'] ?? 255) . ')',
            'char'         => 'CHAR(' . (int) $o['length'] . ')',
            'text', 'longText' => 'TEXT',
            'uuid'         => 'UUID',
            'integer'      => 'INTEGER',
            'bigInteger'   => 'BIGINT',
            'smallInteger', 'tinyInteger' => 'SMALLINT',
            'decimal'      => 'NUMERIC(' . (int) $o['precision'] . ', ' . (int) $o['scale'] . ')',
            'float'        => 'REAL',
            'double'       => 'DOUBLE PRECISION',
            'boolean'      => 'BOOLEAN',
            'date'         => 'DATE',
            'dateTime', 'timestamp' => 'TIMESTAMP(0) WITHOUT TIME ZONE',
            'time'         => 'TIME(0) WITHOUT TIME ZONE',
            'json'         => 'JSONB',
            'binary'       => 'BYTEA',
            default        => throw new \InvalidArgumentException("Unknown column type [{$column->type}]."),
        };
    }

    protected function booleanLiteral(bool $value): string
    {
        return $value ? 'TRUE' : 'FALSE';
    }

    protected function autoIncrementColumn(ColumnDefinition $column): string
    {
        $type = $column->type === 'bigInteger' ? 'BIGSERIAL' : 'SERIAL';
        return $this->grammar->wrap($column->name) . " {$type} PRIMARY KEY";
    }

    protected function compileDropIndex(Blueprint $blueprint, string $name): array
    {
        return ['DROP INDEX ' . $this->grammar->wrap($name)];
    }

    protected function compileDropForeign(Blueprint $blueprint, array $names): array
    {
        return array_map(fn (string $name) => 'ALTER TABLE ' . $this->table($blueprint->table) . ' DROP CONSTRAINT ' . $this->grammar->wrap($name), $names);
    }

    protected function compileAddForeign(Blueprint $blueprint, array $keys): array
    {
        return array_map(fn (ForeignKeyDefinition $fk) => 'ALTER TABLE ' . $this->table($blueprint->table) . ' ADD ' . $this->foreignKey($fk), $keys);
    }

    protected function compileChange(Blueprint $blueprint, array $columns): array
    {
        return array_map(function (ColumnDefinition $column) use ($blueprint) {
            $current = $this->currentColumn($blueprint->table, $this->currentName($blueprint, $column->name));
            $this->refuseAutoIncrement($column, $current['auto']);

            $name  = $this->grammar->wrap($column->name);
            $type  = $this->type($column);
            $using = $this->conversion($column, $current['type']);
            $steps = [
                ...array_map(fn (string $check) => 'DROP CONSTRAINT ' . $this->grammar->wrap($check), $current['enumChecks']),
                "ALTER COLUMN {$name} DROP DEFAULT", // the old one may not fit the new type
                "ALTER COLUMN {$name} TYPE {$type}" . ($using === null ? '' : " USING {$name}::{$using}"),
                "ALTER COLUMN {$name} " . ($column->nullable ? 'DROP' : 'SET') . ' NOT NULL',
            ];
            if ($column->useCurrent || $column->hasDefault) {
                $steps[] = "ALTER COLUMN {$name} SET DEFAULT " . ($column->useCurrent ? 'CURRENT_TIMESTAMP' : $this->defaultValue($column));
            }
            if (($check = $this->checkConstraint($column)) !== '') {
                $steps[] = 'ADD' . $check;
            }

            return 'ALTER TABLE ' . $this->table($blueprint->table) . ' ' . implode(', ', $steps);
        }, $columns);
    }

    /**
     * The cast that turns the old values into the new type. None for text: an
     * explicit cast to VARCHAR(n) cuts long values, without it they are an error.
     */
    private function conversion(ColumnDefinition $column, string $from): ?string
    {
        $type = $this->type($column);

        return match (true) {
            in_array($column->type, ['string', 'enum', 'char', 'text', 'longText'], true) => null,
            $column->type === 'boolean' => "text::{$type}",       // smallint has no cast to boolean
            $from === 'boolean'         => "integer::{$type}",    // nor boolean to the other numbers
            default                     => $type,
        };
    }

    /**
     * @return array{type: string, auto: bool, enumChecks: list<string>}
     */
    private function currentColumn(string $table, string $column): array
    {
        $query = $this->pdo->prepare(
            'SELECT data_type, is_identity, column_default FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
        );
        $query->execute([$table, $column]);
        $row = $query->fetch(\PDO::FETCH_ASSOC) ?: ['data_type' => '', 'is_identity' => 'NO', 'column_default' => null];

        // enum() is a CHECK with the list of values; other checks on the column stay.
        $query = $this->pdo->prepare(
            "SELECT c.conname, pg_get_constraintdef(c.oid) FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = c.conkey[1]
             WHERE c.contype = 'c' AND array_length(c.conkey, 1) = 1 AND n.nspname = current_schema() AND t.relname = ? AND a.attname = ?"
        );
        $query->execute([$table, $column]);
        /** @var array<string, string> $checks */
        $checks = $query->fetchAll(\PDO::FETCH_KEY_PAIR);

        return [
            'type'       => (string) $row['data_type'],
            'auto'       => $row['is_identity'] === 'YES' || str_starts_with((string) $row['column_default'], 'nextval('),
            'enumChecks' => array_keys(array_filter(
                $checks,
                fn (string $sql) => preg_match("/^CHECK \\(\\(\\(.+\\)::text = (ANY \\(.*|'[^']*'::text)\\)\\)$/s", $sql) === 1
            )),
        ];
    }
}
