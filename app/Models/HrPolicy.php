<?php

namespace App\Models;

use App\Models\Concerns\LimitsGrades;
use Carbon\CarbonImmutable;
use Database\Factories\HrPolicyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A policy or handbook in HR's library. Its PDF lives on a version; `current_version_id` names the one in force. The
 * audience is everyone unless a department, country, company or grades are set, and a person must match each one set.
 *
 * @property string $title
 * @property string|null $summary
 * @property string $category
 * @property bool $important
 * @property bool $requires_signature
 * @property bool $resign_yearly
 * @property int|null $department_id
 * @property string|null $country_code
 * @property int|null $company_id
 * @property int|null $current_version_id
 * @property CarbonImmutable|null $archived_at
 */
class HrPolicy extends Model
{
    /** @use HasFactory<HrPolicyFactory> */
    use HasFactory, LimitsGrades;

    public const CATEGORIES = ['policy' => 'Policy', 'handbook' => 'Handbook'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'important' => 'boolean',
            'requires_signature' => 'boolean',
            'resign_yearly' => 'boolean',
            'department_id' => 'integer',
            'company_id' => 'integer',
            'current_version_id' => 'integer',
            'archived_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HrPolicyVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(HrPolicyVersion::class, 'current_version_id');
    }

    /** @return HasMany<HrPolicyVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(HrPolicyVersion::class)->orderByDesc('id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function forEveryone(): bool
    {
        return $this->department_id === null && $this->country_code === null && $this->company_id === null && ! $this->limitsGrades();
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? 'Policy';
    }
}
