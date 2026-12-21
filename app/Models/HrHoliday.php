<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrHolidayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A public holiday of one country. It is left out of working-day counts only once HR has confirmed it.
 *
 * @property string $country
 * @property CarbonImmutable $date
 * @property string $name
 * @property string $status
 */
class HrHoliday extends Model
{
    /** @use HasFactory<HrHolidayFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const CONFIRMED = 'confirmed';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['date' => 'immutable_date'];
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }
}
