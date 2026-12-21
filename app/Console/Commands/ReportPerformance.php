<?php

namespace App\Console\Commands;

use App\Support\PerformanceLog;
use Illuminate\Console\Command;

/**
 * Sums up storage/logs/performance-{date}.log: which pages were slow and how often, and which queries cost the most
 * time in total, so speed work starts with what people actually wait for.
 */
class ReportPerformance extends Command
{
    protected $signature = 'hr:performance:report
        {--days=7 : How many days of the performance log to read}
        {--top=15 : How many pages and queries to list}';

    protected $description = 'List the slowest pages and the queries that cost the most time, from the performance log';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $top = max(1, (int) $this->option('top'));
        [$requests, $queries, $files, $slowOnlyAfterwards] = $this->read($days);

        if ($files === 0) {
            $this->components->info(sprintf('No performance log in the last %d day(s) yet. Is HR_PERFORMANCE_LOG on?', $days));

            return self::SUCCESS;
        }

        $this->line(sprintf('<options=bold>Slow pages</> (over %s ms), last %d day(s): %d', config('hr.performance.slow_request_ms'), $days, array_sum(array_map('count', array_column($requests, 'ms')))));
        $this->table(['Page', 'Times', 'Median ms', 'Slowest ms', 'Avg queries', 'Avg DB ms', 'Avg other ms'], array_map(fn (array $page): array => [
            $page['key'],
            count($page['ms']),
            number_format(self::percentile($page['ms'], 50)),
            number_format(max($page['ms'])),
            number_format(array_sum($page['queries']) / count($page['queries'])),
            number_format(array_sum($page['query_ms']) / count($page['query_ms'])),
            number_format(max(0, array_sum($page['ms']) - array_sum($page['query_ms'])) / count($page['ms'])),
        ], array_slice(self::byTotal($requests), 0, $top)));

        if ($slowOnlyAfterwards > 0) {
            $this->line(sprintf('Left out: %d page(s) that answered in time and were slow only in work done after the response.', $slowOnlyAfterwards));
        }

        $this->line(sprintf('<options=bold>Slow queries</> (over %s ms), by total time', config('hr.performance.slow_query_ms')));
        $this->table(['Query', 'Times', 'Total s', 'Slowest ms', 'Mostly from'], array_map(fn (array $query): array => [
            mb_strimwidth($query['key'], 0, 110, '…'),
            count($query['ms']),
            number_format(array_sum($query['ms']) / 1000, 1),
            number_format(max($query['ms'])),
            self::mostCommon($query['where']),
        ], array_slice(self::byTotal($queries), 0, $top)));

        return self::SUCCESS;
    }

    /**
     * @return array{0: array<string, array{key: string, ms: list<int>, queries: list<int>, query_ms: list<int>}>, 1: array<string, array{key: string, ms: list<int>, where: list<string>}>, 2: int, 3: int}
     */
    private function read(int $days): array
    {
        $requests = [];
        $queries = [];
        $files = 0;
        $slowOnlyAfterwards = 0;
        $slow = (int) config('hr.performance.slow_request_ms', 2000);

        for ($day = 0; $day < $days; $day++) {
            $file = storage_path('logs/'.PerformanceLog::CHANNEL.'-'.now()->subDays($day)->format('Y-m-d').'.log');
            $handle = is_readable($file) ? fopen($file, 'rb') : false;

            if ($handle === false) {
                continue;
            }
            $files++;

            while (($line = fgets($handle)) !== false) {
                if (preg_match('/\.INFO: (slow_query|slow_request) (\{.*\})/', $line, $match) !== 1) {
                    continue;
                }
                $entry = json_decode(preg_replace('/\s*\[\]\s*$/', '', $match[2]) ?? '', true);

                if (! is_array($entry) || ! isset($entry['ms'])) {
                    continue;
                }

                if ($match[1] === 'slow_request') {
                    // A page is as slow as the wait for its response; entries from before that was logged have only "ms".
                    $waited = (int) ($entry['waited_ms'] ?? $entry['ms']);

                    if ($waited < $slow) {
                        $slowOnlyAfterwards++;

                        continue;
                    }
                    $key = ($entry['method'] ?? '?').' '.($entry['route'] ?? '?');
                    $requests[$key]['key'] = $key;
                    $requests[$key]['ms'][] = $waited;
                    $requests[$key]['queries'][] = (int) ($entry['queries'] ?? 0);
                    $requests[$key]['query_ms'][] = (int) ($entry['query_ms'] ?? 0);
                } else {
                    // Lists of ids differ on every call; "in (?, ?, ?)" and "in (?)" are the same query.
                    $key = (string) preg_replace('/\(\s*\?(?:\s*,\s*\?)*\s*\)/', '(?…)', (string) ($entry['sql'] ?? ''));
                    $queries[$key]['key'] = $key;
                    $queries[$key]['ms'][] = (int) $entry['ms'];
                    $queries[$key]['where'][] = (string) ($entry['where'] ?? '?');
                }
            }
            fclose($handle);
        }

        return [$requests, $queries, $files, $slowOnlyAfterwards];
    }

    /**
     * @template T of array{ms: list<int>}
     *
     * @param  array<string, T>  $groups
     * @return list<T> Groups with the most time spent first.
     */
    private static function byTotal(array $groups): array
    {
        usort($groups, fn (array $a, array $b): int => array_sum($b['ms']) <=> array_sum($a['ms']));

        return $groups;
    }

    /** @param  list<int>  $values */
    private static function percentile(array $values, int $percent): int
    {
        sort($values);

        return $values[(int) floor(($percent / 100) * (count($values) - 1))];
    }

    /** @param  list<string>  $values */
    private static function mostCommon(array $values): string
    {
        $counts = array_count_values($values);
        arsort($counts);

        return (string) array_key_first($counts);
    }
}
