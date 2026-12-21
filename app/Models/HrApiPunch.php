<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrApiPunchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One clock-in or clock-out an API client posted (App\Hr\Integrations\ApiPunches). The client's own id for it
 * (`external_id`) is unique per client, so posting the same punch again changes nothing. `work_date` and `local_time`
 * are the punch in the time zone of the person's company.
 *
 * @property int $client_id
 * @property string $external_id
 * @property int $user_id
 * @property CarbonImmutable $punched_at
 * @property CarbonImmutable $work_date
 * @property string $local_time
 * @property string $direction
 */
class HrApiPunch extends Model
{
    /** @use HasFactory<HrApiPunchFactory> */
    use HasFactory;

    public const IN = 'in';

    public const OUT = 'out';

    /** @var list<string> */
    protected $fillable = ['client_id', 'external_id', 'user_id', 'punched_at', 'work_date', 'local_time', 'direction'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'user_id' => 'integer',
            'punched_at' => 'immutable_datetime',
            'work_date' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<HrApiClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(HrApiClient::class, 'client_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
