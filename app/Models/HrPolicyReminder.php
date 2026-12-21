<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The last day a person was reminded to sign a policy, so the daily reminder does not repeat within a week.
 *
 * @property int $hr_policy_id
 * @property int $user_id
 * @property CarbonImmutable $last_reminded_on
 */
class HrPolicyReminder extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hr_policy_id' => 'integer',
            'user_id' => 'integer',
            'last_reminded_on' => 'immutable_date',
        ];
    }
}
