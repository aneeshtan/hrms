<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrAttendanceImport;
use App\Models\User;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * The day from which door attendance counts. Until HR sets it, and for every day before it, nobody is shown as absent
 * or late, asked to explain a day or reported in the digest: people may not have been told to use the door, and days
 * may be missing from the scanner. HR can set it once HR Centre is open to everyone and the daily report arrives on
 * its own.
 */
#[Scoped]
final class DoorStart
{
    public const SETTING = 'hr_attendance_counts_from';

    /** The daily report is trusted once it came in by itself on this many of the last days, weekends included. */
    public const REPORT_DAYS = 5;

    public const REPORT_WINDOW = 10;

    /** Days without an automatic report before it counts as stopped; long enough for a weekend. */
    private const REPORT_GAP = 3;

    private ?string $from = null;

    private bool $read = false;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** The first day that counts, or null when door attendance has not been started. */
    public function from(): ?CarbonImmutable
    {
        if (! $this->read) {
            $this->from = $this->settings->get(self::SETTING, config('hr.attendance.counts_from')) ?: null;
            $this->read = true;
        }

        return $this->from === null ? null : CarbonImmutable::parse($this->from, 'UTC');
    }

    public function counts(CarbonImmutable|string $date): bool
    {
        $from = $this->from();
        $key = is_string($date) ? $date : $date->toDateString();

        return $from !== null && $key >= $from->toDateString();
    }

    /**
     * What has to be in place first.
     *
     * @return array{reports: int, last: CarbonImmutable|null, automatic: bool, ready: bool}
     */
    public function readiness(): array
    {
        $today = LeaveDesk::today();
        $days = HrAttendanceImport::query()
            ->where('source', HrAttendanceImport::API)
            ->where('rows_read', '>', 0)
            ->where('created_at', '>=', now()->subDays(self::REPORT_WINDOW))
            ->orderBy('created_at')
            ->pluck('created_at')
            ->map(fn ($at): string => CarbonImmutable::parse($at)->setTimezone('Asia/Dubai')->toDateString())
            ->unique()
            ->values();
        $last = $days->isEmpty() ? null : CarbonImmutable::parse($days->last(), 'UTC');
        $automatic = $days->count() >= self::REPORT_DAYS && $last->toDateString() >= $today->subDays(self::REPORT_GAP)->toDateString();

        return [
            'reports' => $days->count(),
            'last' => $last,
            'automatic' => $automatic,
            'ready' => $automatic,
        ];
    }

    public function start(CarbonImmutable $from, User $actor): void
    {
        $ready = $this->readiness();

        if (! $ready['automatic']) {
            throw new LeaveDenied('The daily report does not arrive on its own yet. Start door attendance once it does.');
        }

        if ($from->toDateString() < LeaveDesk::today()->toDateString()) {
            throw new LeaveDenied('Choose today or a later day, so nobody is asked about days before they were told.');
        }

        $this->save($from->toDateString(), $actor);
    }

    public function stop(User $actor): void
    {
        $this->save('', $actor);
    }

    private function save(string $from, User $actor): void
    {
        $before = $this->from()?->toDateString();
        $this->settings->set(self::SETTING, $from, $actor);
        $this->from = $from ?: null;
        $this->read = true;
        $this->audit->record('hr_door_attendance_'.($from === '' ? 'stopped' : 'started'), $actor, 'setting', self::SETTING, ['from' => $before], ['from' => $from ?: null]);
    }
}
