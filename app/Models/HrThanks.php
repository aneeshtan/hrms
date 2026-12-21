<?php

namespace App\Models;

use Database\Factories\HrThanksFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A thank-you from one colleague to another, under one of the company values.
 *
 * @property int $id
 * @property int $from_user_id
 * @property int $to_user_id
 * @property string $value
 * @property string $message
 * @property Carbon|null $hidden_at
 */
class HrThanks extends Model
{
    /** @use HasFactory<HrThanksFactory> */
    use HasFactory;

    protected $table = 'hr_thanks';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['from_user_id' => 'integer', 'to_user_id' => 'integer', 'hidden_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
