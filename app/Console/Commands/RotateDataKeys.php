<?php

namespace App\Console\Commands;

use App\Security\DataVault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('hr:data-key:rotate {--dry-run : Count values that need re-encryption without changing them}')]
#[Description('Re-encrypt vaulted values with the current data key (HR_DATA_KEY_ID)')]
class RotateDataKeys extends Command
{
    /**
     * Execute the console command. Rows changed after they were read are skipped, because the update matches the old value.
     * Compressed values stay compressed.
     */
    public function handle(DataVault $vault): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $total = 0;

        foreach (config('hr.vaulted_columns') as $table => $columns) {
            foreach ($columns as $column) {
                $count = 0;

                DB::table($table)->select(['id', $column])->whereNotNull($column)->orderBy('id')
                    ->chunkById(200, function ($rows) use ($vault, $table, $column, $dryRun, &$count): void {
                        foreach ($rows as $row) {
                            $value = (string) $row->{$column};

                            if (! $vault->isVaultPayload($value) || ! $vault->needsReencryption($value)) {
                                continue;
                            }

                            $count++;

                            if (! $dryRun) {
                                DB::table($table)->where('id', $row->id)->where($column, $value)
                                    ->update([$column => $vault->reencrypt($value)]);
                            }
                        }
                    });

                $this->line(sprintf('%s.%s: %d %s', $table, $column, $count, $dryRun ? 'to re-encrypt' : 're-encrypted'));
                $total += $count;
            }
        }

        if ($total === 0) {
            $this->info('Every vaulted value uses the current key.');
        } else {
            $this->info(sprintf('%d %s %s', $total, Str::plural('value', $total), $dryRun ? 'need re-encryption.' : 're-encrypted.'));
        }

        return self::SUCCESS;
    }
}
