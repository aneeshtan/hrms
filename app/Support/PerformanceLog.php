<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes slow database queries and slow pages to storage/logs/performance-{date}.log, so the pages and queries worth
 * speeding up can be found from real use (hr:performance:report sums them up). Queries are logged with their "?"
 * placeholders and never their values, and pages by their route, never their full address, so no personal data is
 * written. Thresholds and the on/off switch are in config hr.performance.
 *
 * One instance per request or command: it also counts the queries a page ran, for the slow-page entry.
 */
final class PerformanceLog
{
    public const CHANNEL = 'performance';

    private const SQL_CHARS = 2000;

    private int $queries = 0;

    private float $queryMilliseconds = 0.0;

    private ?CarbonInterface $respondedAt = null;

    /**
     * Marks the moment the response has gone out. Work that runs after it (a staff notice sent after the response)
     * is time nobody waits for, so the slow-page entry reports it apart.
     */
    public function responded(): void
    {
        $this->respondedAt ??= now();
    }

    public function query(QueryExecuted $query): void
    {
        $this->queries++;
        $this->queryMilliseconds += $query->time;

        if (! config('hr.performance.enabled') || $query->time < (float) config('hr.performance.slow_query_ms', 500)) {
            return;
        }

        $this->write('slow_query', [
            'ms' => (int) round($query->time),
            'sql' => mb_substr((string) preg_replace('/\s+/', ' ', $query->sql), 0, self::SQL_CHARS),
            'connection' => $query->connectionName,
            'where' => self::where(),
        ]);
    }

    public function request(CarbonInterface $startedAt, Request $request, Response $response): void
    {
        $milliseconds = (int) round($startedAt->diffInMilliseconds(now(), true));

        if (! config('hr.performance.enabled') || $milliseconds < (int) config('hr.performance.slow_request_ms', 2000)) {
            return;
        }

        $route = $request->route();
        $user = $request->user();
        $waited = $this->respondedAt !== null ? min($milliseconds, (int) round($startedAt->diffInMilliseconds($this->respondedAt, true))) : $milliseconds;

        $this->write('slow_request', [
            'ms' => $milliseconds,
            // How long the person waited for the response, and how long the work after it took.
            'waited_ms' => $waited,
            'after_ms' => $milliseconds - $waited,
            'method' => $request->method(),
            'route' => $route?->getName() ?? ($route !== null ? '/'.ltrim($route->uri(), '/') : 'unmatched'),
            'status' => $response->getStatusCode(),
            'queries' => $this->queries,
            'query_ms' => (int) round($this->queryMilliseconds),
            // Time spent outside the database: PHP work, or waiting on mail and other services.
            'other_ms' => max(0, $milliseconds - (int) round($this->queryMilliseconds)),
            'memory_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'user_id' => $user?->getAuthIdentifier(),
            'role' => $user !== null && isset($user->role) ? (is_object($user->role) ? $user->role->value : (string) $user->role) : null,
        ]);
    }

    /** The route being served, or the artisan command being run, so console work can be told apart from pages. */
    private static function where(): string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return 'artisan '.($_SERVER['argv'][1] ?? '?');
        }

        $route = request()->route();

        return $route?->getName() ?? ($route !== null ? '/'.ltrim($route->uri(), '/') : 'unmatched');
    }

    /** @param  array<string, mixed>  $context */
    private function write(string $type, array $context): void
    {
        try {
            Log::channel(self::CHANNEL)->info($type, $context);
        } catch (Throwable) {
            // Measuring must never break the page or command it measures.
        }
    }
}
