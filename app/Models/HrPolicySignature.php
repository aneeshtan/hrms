<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A person's "I have read and accept this policy" on one version of it. A signature is a record of what happened: it
 * is written once and is never changed or removed.
 *
 * @property int $hr_policy_id
 * @property int $hr_policy_version_id
 * @property int $user_id
 * @property CarbonImmutable $signed_at
 * @property string|null $ip
 */
class HrPolicySignature extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A policy signature is never changed.'));
        static::deleting(fn () => throw new LogicException('A policy signature is never removed.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_policy_id' => 'integer',
            'hr_policy_version_id' => 'integer',
            'user_id' => 'integer',
            'signed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<HrPolicyVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(HrPolicyVersion::class, 'hr_policy_version_id');
    }
}
