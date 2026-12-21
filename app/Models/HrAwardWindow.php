<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrAwardWindowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The dates between which staff nominate colleagues for a peer award.
 *
 * @property int $id
 * @property string $name
 * @property CarbonImmutable $opens_on
 * @property CarbonImmutable $closes_on
 */
class HrAwardWindow extends Model
{
    /** @use HasFactory<HrAwardWindowFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['opens_on' => 'immutable_date', 'closes_on' => 'immutable_date'];
    }

    /** @return HasMany<HrAwardNomination, $this> */
    public function nominations(): HasMany
    {
        return $this->hasMany(HrAwardNomination::class, 'window_id');
    }

    public function isOpen(CarbonImmutable $today): bool
    {
        return $this->opens_on->lte($today) && $this->closes_on->gte($today);
    }

    public function period(): string
    {
        return $this->opens_on->format('j M Y').' to '.$this->closes_on->format('j M Y');
    }
}
