<?php

namespace App\Models;

use App\Hr\ChecklistKind;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a person's onboarding or exit checklist. With no assignee it belongs to HR.
 *
 * @property int $user_id
 * @property ChecklistKind $kind
 * @property string $title
 * @property int|null $assignee_id
 * @property CarbonImmutable|null $due_on
 * @property CarbonImmutable|null $done_at
 * @property int|null $done_by
 */
class EmployeeTask extends Model
{
    /** @use HasFactory<EmployeeTaskFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kind' => ChecklistKind::class,
            'assignee_id' => 'integer',
            'due_on' => 'immutable_date',
            'done_at' => 'immutable_datetime',
            'done_by' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** The person the step is about. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function isDone(): bool
    {
        return $this->done_at !== null;
    }
}
