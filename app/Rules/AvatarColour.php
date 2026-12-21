<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Live office character colour: the index of one of the swatches hr-office-sprite.js offers, or any colour picked
 * freely, written '#rrggbb'.
 */
class AvatarColour implements ValidationRule
{
    public function __construct(private readonly int $swatches) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1) {
            return;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            if ((int) $value >= 0 && (int) $value < $this->swatches) {
                return;
            }
        }

        $fail('Choose one of the colours offered, or a colour written as #rrggbb.');
    }

    /** The saved form: a swatch as its index, a free colour as lower-case '#rrggbb'. */
    public static function normalise(mixed $value): int|string
    {
        return is_string($value) && str_starts_with($value, '#') ? strtolower($value) : (int) $value;
    }
}
