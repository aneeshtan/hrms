<?php

namespace App\Hr\Shifts;

use App\Models\HrShift;

/**
 * The hours one person works on one day, as their roster and their company give them. `kind` is "shift" for a
 * rostered shift, "off" for a rostered day off, or "general" when nothing is rostered and the company's office hours
 * apply (the general shift). `source` says where it came from: a one-off day, the weekly pattern, or the company.
 */
final readonly class ShiftDay
{
    public const SHIFT = 'shift';

    public const OFF = 'off';

    public const GENERAL = 'general';

    public const FROM_DAY = 'day';

    public const FROM_PATTERN = 'pattern';

    public const FROM_COMPANY = 'company';

    /** How long after a night shift ends a punch still belongs to it, in minutes. */
    public const AFTER_END_MINUTES = 360;

    public function __construct(
        public string $kind,
        public string $start,
        public string $end,
        public int $grace,
        public int $breakMinutes = 0,
        public string $source = self::FROM_COMPANY,
        public ?HrShift $shift = null,
    ) {}

    /** The general shift: the company's office hours. */
    public static function general(string $start, string $end, int $grace): self
    {
        return new self(self::GENERAL, $start, $end, $grace);
    }

    public static function ofShift(HrShift $shift, string $source): self
    {
        return new self(self::SHIFT, $shift->starts_at, $shift->ends_at, $shift->grace_minutes, $shift->break_minutes, $source, $shift);
    }

    /** A rostered day off; the hours are kept so a punch on it can still be read. */
    public static function off(string $start, string $end, int $grace, string $source): self
    {
        return new self(self::OFF, $start, $end, $grace, 0, $source);
    }

    /** Whether the roster decides this day (a shift or a day off), rather than the company. */
    public function isRostered(): bool
    {
        return $this->source !== self::FROM_COMPANY;
    }

    public function isOff(): bool
    {
        return $this->kind === self::OFF;
    }

    public function crossesMidnight(): bool
    {
        return $this->end <= $this->start;
    }

    /** Minutes after the day's midnight the shift starts. */
    public function startMinute(): int
    {
        return self::minuteOf($this->start);
    }

    /** Minutes after the day's midnight the shift ends: past 1440 when it ends the next day. */
    public function endMinute(): int
    {
        return self::minuteOf($this->end) + ($this->crossesMidnight() ? 1440 : 0);
    }

    /** The minutes of work expected: start to end less the unpaid break. Nothing on a day off. */
    public function expectedMinutes(): int
    {
        return $this->isOff() ? 0 : max(0, $this->endMinute() - $this->startMinute() - $this->breakMinutes);
    }

    /**
     * Where a clock time of the day falls, in minutes after the day's midnight. On a shift that ends the next day, an
     * early-morning time is the next day's: it counts past 1440.
     */
    public function position(string $time): int
    {
        $minute = self::minuteOf($time);

        return $this->crossesMidnight() && $minute < $this->startMinute() - 240 ? $minute + 1440 : $minute;
    }

    /** "Morning 07:00–15:00", "Day off" or "Office hours 09:00–18:00". */
    public function label(): string
    {
        return match ($this->kind) {
            self::OFF => 'Day off',
            self::SHIFT => ($this->shift?->name ?? 'Shift').' '.$this->start.'–'.$this->end,
            default => 'Office hours '.$this->start.'–'.$this->end,
        };
    }

    /** The CSS class of the shift's colour, for the roster and "My shifts". */
    public function colourClass(): string
    {
        return match ($this->kind) {
            self::OFF => 'shift-off',
            self::SHIFT => $this->shift?->colourClass() ?? 'shift-gray',
            default => 'shift-general',
        };
    }

    /** "09:15" or "09:15:30" as minutes after midnight. */
    public static function minuteOf(string $time): int
    {
        $parts = array_map('intval', explode(':', $time)) + [0, 0];

        return $parts[0] * 60 + $parts[1];
    }
}
