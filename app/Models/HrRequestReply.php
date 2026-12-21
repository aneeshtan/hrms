<?php

namespace App\Models;

use App\Casts\Vaulted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reply under an HR request. An internal reply is a note between the people handling the request: the person who
 * raised it never sees it. The text is encrypted, as the request's details are.
 *
 * @property int $hr_request_id
 * @property int|null $user_id
 * @property string $body
 * @property bool $internal
 */
class HrRequestReply extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_request_id' => 'integer',
            'user_id' => 'integer',
            'body' => Vaulted::class,
            'internal' => 'boolean',
        ];
    }

    /** @return BelongsTo<HrRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(HrRequest::class, 'hr_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
