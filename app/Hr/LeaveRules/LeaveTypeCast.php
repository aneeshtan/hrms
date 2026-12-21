<?php

namespace App\Hr\LeaveRules;

use App\Hr\LeaveType;
use BackedEnum;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads a stored leave-type key as the built-in App\Hr\LeaveType case it names, or as a CustomLeaveType when HR
 * entered the kind as data. The column keeps the plain key either way.
 *
 * @implements CastsAttributes<LeaveType|CustomLeaveType, LeaveType|CustomLeaveType|string>
 */
final class LeaveTypeCast implements CastsAttributes, SerializesCastableAttributes
{
    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): LeaveType|CustomLeaveType|null
    {
        if ($value === null) {
            return null;
        }

        return LeaveType::tryFrom((string) $value) ?? new CustomLeaveType((string) $value);
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof CustomLeaveType => $value->value,
            default => (string) $value,
        };
    }

    /** @param  array<string, mixed>  $attributes */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value?->value;
    }
}
