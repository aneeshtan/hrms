<?php

namespace App\Support;

use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Checks a MariaDB/MySQL schema against itself. SQLite, which the test suite uses, does not compare foreign key column
 * types, so a foreignId() pointing at a char(36) UUID passes tests and only fails on the real database. This reads
 * information_schema and reports every foreign key whose column differs from the referenced column.
 */
final class SchemaIntegrity
{
    public function __construct(private readonly Connection $connection)
    {
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new InvalidArgumentException('Schema integrity checks need a MariaDB or MySQL connection.');
        }
    }

    /**
     * Every foreign key with both column definitions and its delete rule.
     *
     * @param  list<string>  $tables  Limit to these referencing tables; empty means the whole schema.
     * @return list<array<string, string>>
     */
    public function foreignKeys(array $tables = []): array
    {
        $query = $this->connection->table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.COLUMNS as c', function ($join): void {
                $join->on('c.TABLE_SCHEMA', '=', 'k.TABLE_SCHEMA')->on('c.TABLE_NAME', '=', 'k.TABLE_NAME')->on('c.COLUMN_NAME', '=', 'k.COLUMN_NAME');
            })
            ->join('information_schema.COLUMNS as r', function ($join): void {
                $join->on('r.TABLE_SCHEMA', '=', 'k.REFERENCED_TABLE_SCHEMA')->on('r.TABLE_NAME', '=', 'k.REFERENCED_TABLE_NAME')->on('r.COLUMN_NAME', '=', 'k.REFERENCED_COLUMN_NAME');
            })
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as rc', function ($join): void {
                $join->on('rc.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('rc.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME')->on('rc.TABLE_NAME', '=', 'k.TABLE_NAME');
            })
            ->where('k.TABLE_SCHEMA', $this->connection->getDatabaseName())
            ->whereNotNull('k.REFERENCED_TABLE_NAME')
            ->orderBy('k.TABLE_NAME')->orderBy('k.COLUMN_NAME');

        if ($tables !== []) {
            $query->whereIn('k.TABLE_NAME', $tables);
        }

        return $query->get([
            'k.TABLE_NAME as table', 'k.COLUMN_NAME as column', 'k.CONSTRAINT_NAME as constraint',
            'c.COLUMN_TYPE as column_type', 'c.COLLATION_NAME as column_collation', 'c.IS_NULLABLE as nullable',
            'k.REFERENCED_TABLE_NAME as referenced_table', 'k.REFERENCED_COLUMN_NAME as referenced_column',
            'r.COLUMN_TYPE as referenced_type', 'r.COLLATION_NAME as referenced_collation',
            'rc.DELETE_RULE as on_delete', 'rc.UPDATE_RULE as on_update',
        ])->map(fn (object $row): array => array_map(fn (mixed $value): string => (string) $value, (array) $row))->all();
    }

    /**
     * Foreign keys whose column type (including length and signedness) or collation differs from the referenced column.
     *
     * @param  list<string>  $tables
     * @return list<array<string, string>>
     */
    public function foreignKeyMismatches(array $tables = []): array
    {
        return array_values(array_filter($this->foreignKeys($tables), static fn (array $fk): bool => mb_strtolower($fk['column_type']) !== mb_strtolower($fk['referenced_type'])
            || $fk['column_collation'] !== $fk['referenced_collation']));
    }

    /**
     * Index name => ordered column list for a table.
     *
     * @return array<string, list<string>>
     */
    public function indexes(string $table): array
    {
        $indexes = [];

        foreach ($this->connection->table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $this->connection->getDatabaseName())->where('TABLE_NAME', $table)
            ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')
            ->get(['INDEX_NAME as name', 'COLUMN_NAME as column']) as $row) {
            $indexes[(string) $row->name][] = (string) $row->column;
        }

        return $indexes;
    }
}
