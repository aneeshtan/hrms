<?php

namespace App\Models;

use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A department an administrator defines (App\Team\Departments). A person belongs to one department at most
 * (users.department_id); the head is always one of its members. Someone with a double role also works in other
 * departments as a shared member (department_shared_members), keeping their main one. An archived department has no
 * members and no shared members.
 *
 * @property int $id
 * @property string $name
 * @property int|null $head_user_id
 * @property int|null $second_head_user_id Leads the department beside the head, with their own team on the chart.
 * @property int $sort_order
 * @property Carbon|null $archived_at
 */
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'head_user_id' => 'integer',
            'second_head_user_id' => 'integer',
            'sort_order' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(User::class, 'head_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function secondHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_head_user_id');
    }

    /** @return HasMany<User, $this> Everyone placed in the department, active or not. */
    public function members(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return BelongsToMany<User, $this> People from other departments who also work here (a double role). */
    public function sharedMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'department_shared_members')->withTimestamps();
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /** @param  Builder<self>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name')->orderBy('id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
