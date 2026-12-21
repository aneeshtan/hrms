<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company announcement from HR, shown at the top of the Recognition page until it expires.
 *
 * @property int $id
 * @property string $title
 * @property string $body
 * @property bool $is_pinned
 * @property CarbonImmutable|null $expires_on
 */
class HrAnnouncement extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_pinned' => 'boolean', 'expires_on' => 'immutable_date'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
