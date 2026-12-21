<?php

namespace App\Console\Commands;

use App\Support\SchemaIntegrity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: lists foreign keys with both column definitions and fails when any type or collation differs.
 */
#[Signature('hr:schema:verify {--table=* : Only check foreign keys declared on these tables} {--list : Print every checked foreign key}')]
#[Description('Verify every foreign key column matches the referenced column type and collation (MariaDB/MySQL, read-only)')]
class VerifySchema extends Command
{
    public function handle(): int
    {
        $integrity = new SchemaIntegrity(DB::connection());
        $tables = array_values(array_filter((array) $this->option('table')));
        $foreignKeys = $integrity->foreignKeys($tables);

        $this->line(sprintf('Database %s: %d foreign keys checked.', DB::connection()->getDatabaseName(), count($foreignKeys)));

        if ($this->option('list')) {
            $this->table(['table.column', 'type', 'references', 'referenced type', 'on delete'], array_map(fn (array $fk): array => [
                $fk['table'].'.'.$fk['column'], $fk['column_type'].($fk['nullable'] === 'YES' ? ' null' : ''),
                $fk['referenced_table'].'.'.$fk['referenced_column'], $fk['referenced_type'], $fk['on_delete'],
            ], $foreignKeys));
        }

        $mismatches = $integrity->foreignKeyMismatches($tables);

        foreach ($mismatches as $fk) {
            $this->error(sprintf('%s.%s is %s (%s) but %s.%s is %s (%s)', $fk['table'], $fk['column'], $fk['column_type'], $fk['column_collation'] ?: '-',
                $fk['referenced_table'], $fk['referenced_column'], $fk['referenced_type'], $fk['referenced_collation'] ?: '-'));
        }

        if ($mismatches !== []) {
            return self::FAILURE;
        }

        $this->info('Every foreign key column matches its referenced column.');

        return self::SUCCESS;
    }
}
