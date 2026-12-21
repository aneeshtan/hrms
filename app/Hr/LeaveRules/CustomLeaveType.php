<?php

namespace App\Hr\LeaveRules;

use App\Models\HrLeaveType;

/**
 * A kind of leave HR entered that is not one of the built-in ones. It stands where an App\Hr\LeaveType case would on
 * a leave request, answering the same questions (`value`, `label()`, `hasAllowance()`).
 */
final class CustomLeaveType
{
    private ?string $label = null;

    public function __construct(public readonly string $value) {}

    /** The label HR gave it; the key itself, made readable, when the kind has since been removed. */
    public function label(): string
    {
        return $this->label ??= app('cache')->store('array')->rememberForever(
            'hr_leave_type_label:'.$this->value,
            fn (): string => HrLeaveType::query()->where('key', $this->value)->orderBy('status')->orderBy('id')->value('label')
                ?? ucfirst(str_replace('_', ' ', $this->value)),
        );
    }

    /** The yearly balance lines are looked up by key; a custom kind has one only when HR gave it an allowance. */
    public function hasAllowance(): bool
    {
        return false;
    }
}
