<?php

namespace App\Models;

use Database\Factories\HrShiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shift of a company or branch: when it starts and ends (the end may be after midnight, the next day), the unpaid
 * break, the minutes of grace before someone is late, and a colour from a fixed set so the roster reads at a glance.
 *
 * @property int $company_id
 * @property string $name
 * @property string $starts_at
 * @property string $ends_at
 * @property int $break_minutes
 * @property int $grace_minutes
 * @property string $colour
 * @property bool $is_active
 */
class HrShift extends Model
{
    /** @use HasFactory<HrShiftFactory> */
    use HasFactory;

    /** The colours a shift can have, each a CSS class of public/assets/css/hr-roster.css. */
    public const COLOURS = ['blue' => 'Blue', 'green' => 'Green', 'amber' => 'Amber', 'purple' => 'Purple', 'teal' => 'Teal', 'red' => 'Red', 'gray' => 'Grey'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['break_minutes' => 0, 'grace_minutes' => 0, 'colour' => 'blue', 'is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'break_minutes' => 'integer',
            'grace_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** Whether the shift ends the next day. */
    public function crossesMidnight(): bool
    {
        return $this->ends_at <= $this->starts_at;
    }

    /** The CSS class of its colour. */
    public function colourClass(): string
    {
        return 'shift-'.(array_key_exists($this->colour, self::COLOURS) ? $this->colour : 'gray');
    }

    /** "Morning, 07:00 to 15:00". */
    public function describe(): string
    {
        return $this->name.', '.$this->starts_at.' to '.$this->ends_at.($this->crossesMidnight() ? ' the next day' : '');
    }
}
