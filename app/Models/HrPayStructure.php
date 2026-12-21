<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Database\Factories\HrPayStructureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's pay components from a date on, beside the four parts of pay kept on the staff file: the amounts of their
 * other fixed earnings, deductions and employer costs, and the percentage components switched off for them. A change
 * is a new row, so the rows together are the history. The amounts are encrypted.
 *
 * @property int $user_id
 * @property CarbonImmutable $effective_on
 * @property string $currency
 * @property string|null $lines
 * @property string|null $reason
 * @property int|null $created_by
 */
class HrPayStructure extends Model
{
    /** @use HasFactory<HrPayStructureFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'effective_on' => 'immutable_date',
            'lines' => Vaulted::class,
            'created_by' => 'integer',
        ];
    }

    /**
     * The monthly amount of each component by its code.
     *
     * @return array<string, float>
     */
    public function amounts(): array
    {
        $lines = (array) json_decode((string) ($this->lines ?? '{}'), true);

        return array_map(fn ($amount): float => round((float) $amount, 2), (array) ($lines['amounts'] ?? []));
    }

    /**
     * The codes of percentage components that do not apply to this person.
     *
     * @return list<string>
     */
    public function off(): array
    {
        $lines = (array) json_decode((string) ($this->lines ?? '{}'), true);

        return array_values(array_map('strval', (array) ($lines['off'] ?? [])));
    }

    /**
     * @param  array<string, float|int|string>  $amounts
     * @param  list<string>  $off
     */
    public function setLines(array $amounts, array $off): void
    {
        $this->lines = json_encode([
            'amounts' => array_map(fn ($amount): string => number_format((float) $amount, 2, '.', ''), $amounts),
            'off' => array_values($off),
        ], JSON_THROW_ON_ERROR);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
