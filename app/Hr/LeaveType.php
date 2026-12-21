<?php

namespace App\Hr;

/**
 * The kinds of leave a person asks for. Annual and sick leave have a yearly allowance in working days; the others are
 * recorded without a balance.
 */
enum LeaveType: string
{
    case Annual = 'annual';
    case Sick = 'sick';
    case CompOff = 'comp_off';
    case Unpaid = 'unpaid';
    case Maternity = 'maternity';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Annual leave',
            self::Sick => 'Sick leave',
            self::CompOff => 'Comp off',
            self::Unpaid => 'Unpaid leave',
            self::Maternity => 'Maternity or parental leave',
            self::Other => 'Other leave',
        };
    }

    /** Whether a yearly allowance is kept for it. */
    public function hasAllowance(): bool
    {
        return $this === self::Annual || $this === self::Sick;
    }
}
