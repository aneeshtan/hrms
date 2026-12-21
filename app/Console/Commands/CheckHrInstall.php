<?php

namespace App\Console\Commands;

use App\Edition\InstallChecks;
use Illuminate\Console\Command;

/**
 * The read-only health check of an HR-edition install (App\Edition\InstallChecks). It changes nothing and contacts
 * nothing outside this server, so an operator can run it at any time; the exit code is 1 when any check fails.
 */
class CheckHrInstall extends Command
{
    protected $signature = 'hr:doctor {--json : Print the result as JSON, for monitoring}';

    protected $description = 'Check an install without changing anything: keys, database and migrations, queue, mail, last backup, debug mode, HTTPS, cookies, two-factor sign-in, administrators, HR access grants and storage. Exits 1 when a check fails.';

    public function handle(InstallChecks $installChecks): int
    {
        $checks = $installChecks->all();
        $passed = InstallChecks::passed($checks);

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $passed, 'checked_at' => now()->toIso8601String(), 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $passed ? self::SUCCESS : self::FAILURE;
        }

        $this->table(['', 'Check', 'Result'], array_map(fn (array $check): array => [strtoupper($check['status']), $check['label'], $check['detail']], $checks));

        $counts = collect($checks)->countBy('status');
        $summary = ($counts[InstallChecks::FAIL] ?? 0).' failed, '.($counts[InstallChecks::WARN] ?? 0).' to look at, '.($counts[InstallChecks::OK] ?? 0).' fine.';
        $passed ? $this->info($summary) : $this->error($summary);

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
