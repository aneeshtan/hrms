<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    public function test_the_nightly_backup_runs_in_the_schedule_timezone(): void
    {
        $backup = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'hr:backup-database'));

        $this->assertSame('Asia/Dubai', config('app.schedule_timezone'));
        $this->assertSame('30 1 * * *', $backup->expression);
        $this->assertSame('Asia/Dubai', (string) $backup->timezone);
    }

    public function test_only_people_area_commands_are_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        $this->assertNotEmpty($commands);
        foreach ($commands as $command) {
            $this->assertMatchesRegularExpression('/(hr:|hr:demo:build|hr:backup-database|queue:work)/', $command);
        }
    }

    public function test_unfiled_bulk_document_scans_are_pruned_every_night(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'hr:document-uploads:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('40 3 * * *', $events->first()->expression);
        $this->assertSame('Asia/Dubai', (string) $events->first()->timezone);
    }

    public function test_linked_installs_sync_every_fifteen_minutes_and_reconcile_every_night(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'hr:links-sync'));
        $changes = $events->first(fn ($event): bool => ! str_contains((string) $event->command, '--full'));
        $full = $events->first(fn ($event): bool => str_contains((string) $event->command, '--full'));

        $this->assertCount(2, $events);
        $this->assertSame('*/15 * * * *', $changes->expression);
        $this->assertTrue($changes->withoutOverlapping);
        $this->assertSame('40 2 * * *', $full->expression);
        $this->assertSame('Asia/Dubai', (string) $full->timezone);
    }
}
