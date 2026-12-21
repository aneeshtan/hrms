<?php

namespace Tests\Feature\Console\Commands;

use App\Auth\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ReportPerformanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $logs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logs = sys_get_temp_dir().'/performance-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->logs);
        $this->app->useStoragePath($this->logs.'/storage');
        File::ensureDirectoryExists($this->logs.'/storage/logs');
        config([
            'logging.channels.performance.path' => $this->logs.'/storage/logs/performance.log',
            'hr.performance' => ['enabled' => true, 'slow_query_ms' => 0, 'slow_request_ms' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->logs);

        parent::tearDown();
    }

    public function test_slow_queries_are_logged_with_placeholders_and_never_their_values(): void
    {
        $user = User::factory()->create(['name' => 'Secret Person Name']);

        DB::table('users')->where('name', 'Secret Person Name')->where('id', $user->id)->count();

        $log = $this->log();
        $this->assertStringContainsString('slow_query', $log);
        $this->assertStringContainsString('where \"name\" = ? and \"id\" = ?', $log);
        $this->assertStringNotContainsString('Secret Person Name', $log);
    }

    public function test_slow_pages_are_logged_by_route_with_their_query_count_and_who_asked(): void
    {
        $user = User::factory()->role(Role::Employee)->create();

        $this->actingAsStaff($user)->get('/hr')->assertSuccessful();

        $entry = collect(explode("\n", $this->log()))->first(fn (string $line): bool => str_contains($line, 'slow_request'));
        $this->assertNotNull($entry);
        $context = json_decode(substr($entry, strpos($entry, '{'), strrpos($entry, '}') - strpos($entry, '{') + 1), true);
        $this->assertSame('GET', $context['method']);
        $this->assertSame('hr.index', $context['route']);
        $this->assertSame(200, $context['status']);
        $this->assertGreaterThan(0, $context['queries']);
        $this->assertSame($user->id, $context['user_id']);
        $this->assertSame(Role::Employee->value, $context['role']);
    }

    public function test_work_done_after_the_response_is_reported_apart_from_the_wait(): void
    {
        $user = User::factory()->role(Role::Employee)->create();
        Route::middleware('web')->get('/slow-afterwards', function () {
            defer(fn () => usleep(120000))->always();

            return 'done';
        });

        $this->actingAsStaff($user)->get('/slow-afterwards')->assertSuccessful();

        $entry = collect(explode("\n", $this->log()))->first(fn (string $line): bool => str_contains($line, 'slow_request'));
        $context = json_decode(substr($entry, strpos($entry, '{'), strrpos($entry, '}') - strpos($entry, '{') + 1), true);
        $this->assertGreaterThanOrEqual(100, $context['after_ms']);
        $this->assertSame($context['ms'], $context['waited_ms'] + $context['after_ms']);
        $this->assertLessThan($context['after_ms'], $context['waited_ms']);
    }

    public function test_nothing_is_logged_when_switched_off_or_under_the_thresholds(): void
    {
        config(['hr.performance.enabled' => false]);
        $user = User::factory()->role(Role::Employee)->create();
        $this->actingAsStaff($user)->get('/hr')->assertSuccessful();

        config(['hr.performance' => ['enabled' => true, 'slow_query_ms' => 60000, 'slow_request_ms' => 60000]]);
        $this->get('/hr')->assertSuccessful();

        $this->assertSame('', $this->log());
    }

    public function test_the_report_ranks_pages_and_queries_by_total_time(): void
    {
        config(['hr.performance.slow_request_ms' => 2000]);
        $line = fn (string $type, array $context): string => '['.now()->format('Y-m-d H:i:s').'] testing.INFO: '.$type.' '.json_encode($context).' []';
        File::put($this->logs.'/storage/logs/performance-'.now()->format('Y-m-d').'.log', implode("\n", [
            $line('slow_request', ['ms' => 2500, 'method' => 'GET', 'route' => 'hr.people.index', 'queries' => 40, 'query_ms' => 900]),
            $line('slow_request', ['ms' => 3500, 'method' => 'GET', 'route' => 'hr.people.index', 'queries' => 60, 'query_ms' => 1500]),
            $line('slow_request', ['ms' => 2100, 'method' => 'GET', 'route' => 'hr.index', 'queries' => 10, 'query_ms' => 100]),
            $line('slow_request', ['ms' => 2200, 'method' => 'POST', 'route' => 'hr.api', 'queries' => 30, 'query_ms' => 200]),
            $line('slow_request', ['ms' => 4000, 'waited_ms' => 300, 'after_ms' => 3700, 'method' => 'POST', 'route' => 'hr.leave.store', 'queries' => 50, 'query_ms' => 60]),
            $line('slow_request', ['ms' => 5000, 'waited_ms' => 2400, 'after_ms' => 2600, 'method' => 'POST', 'route' => 'hr.api', 'queries' => 30, 'query_ms' => 200]),
            $line('slow_query', ['ms' => 700, 'sql' => 'select * from "employee_profiles" where "id" in (?, ?, ?)', 'where' => 'hr.people.index']),
            $line('slow_query', ['ms' => 900, 'sql' => 'select * from "employee_profiles" where "id" in (?)', 'where' => 'hr.people.index']),
            $line('slow_query', ['ms' => 600, 'sql' => 'select count(*) from "users"', 'where' => 'artisan hr:alerts']),
        ])."\n");

        $this->artisan('hr:performance:report', ['--days' => 1])
            ->expectsOutputToContain('Slow pages')
            ->expectsTable(['Page', 'Times', 'Median ms', 'Slowest ms', 'Avg queries', 'Avg DB ms', 'Avg other ms'], [
                ['GET hr.people.index', 2, '2,500', '3,500', '50', '1,200', '1,800'],
                ['POST hr.api', 2, '2,200', '2,400', '30', '200', '2,100'],
                ['GET hr.index', 1, '2,100', '2,100', '10', '100', '2,000'],
            ])
            ->expectsOutputToContain('Left out: 1 page(s)')
            ->expectsTable(['Query', 'Times', 'Total s', 'Slowest ms', 'Mostly from'], [
                ['select * from "employee_profiles" where "id" in (?…)', 2, '1.6', '900', 'hr.people.index'],
                ['select count(*) from "users"', 1, '0.6', '600', 'artisan hr:alerts'],
            ])
            ->assertSuccessful();
    }

    public function test_the_report_says_when_there_is_no_log_yet(): void
    {
        $this->artisan('hr:performance:report')->expectsOutputToContain('No performance log')->assertSuccessful();
    }

    private function log(): string
    {
        $file = $this->logs.'/storage/logs/performance-'.now()->format('Y-m-d').'.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }
}
