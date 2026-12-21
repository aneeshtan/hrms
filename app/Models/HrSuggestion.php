<?php

namespace App\Models;

use App\Casts\Vaulted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An anonymous suggestion from the suggestion box. Nothing on it says who wrote it, and it keeps only the date.
 *
 * @property int $id
 * @property string $body
 * @property CarbonImmutable $posted_on
 * @property string $status
 * @property string|null $reply
 * @property CarbonImmutable|null $replied_on
 */
class HrSuggestion extends Model
{
    public const STATUSES = ['new' => 'New', 'noted' => 'Noted', 'in_progress' => 'In progress', 'done' => 'Done'];

    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['body' => Vaulted::class, 'posted_on' => 'immutable_date', 'replied_on' => 'immutable_date'];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
