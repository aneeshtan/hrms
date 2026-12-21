<?php

namespace App\Models;

use App\Auth\Role;
use App\Casts\Vaulted;
use App\Casts\VaultedJson;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
            'two_factor_secret' => Vaulted::class,
            'two_factor_recovery_codes' => VaultedJson::class,
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_timestep' => 'integer',
            'password_changed_at' => 'datetime',
            'signed_out_at' => 'datetime',
            'last_login_at' => 'datetime',
            'reports_to_id' => 'integer',
            'department_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> The manager this person reports to, for approvals and the org chart. */
    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reports_to_id');
    }

    /** @return HasMany<User, $this> The people who report directly to this person. */
    public function directReports(): HasMany
    {
        return $this->hasMany(User::class, 'reports_to_id');
    }

    /** @return BelongsTo<Department, $this> The department this person belongs to (one at most), set on the Staff accounts page. */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return HasMany<TrustedDevice, $this> */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    /** @return BelongsToMany<Department, $this> Departments they also work in besides their own (a double role). */
    public function sharedDepartments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'department_shared_members')->withTimestamps();
    }

    /** @return HasOne<EmployeeProfile, $this> */
    public function employeeProfile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    /** A person's pay history, newest first. @return HasMany<EmployeePay, $this> */
    public function employeePay(): HasMany
    {
        return $this->hasMany(EmployeePay::class)->orderByDesc('effective_on')->orderByDesc('id');
    }

    /** @return HasMany<EmployeeDependant, $this> */
    public function employeeDependants(): HasMany
    {
        return $this->hasMany(EmployeeDependant::class)->orderBy('id');
    }

    /** @return HasMany<EmployeeDocument, $this> */
    public function employeeDocuments(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /** The steps of this person's own onboarding and exit checklists. @return HasMany<EmployeeTask, $this> */
    public function employeeTasks(): HasMany
    {
        return $this->hasMany(EmployeeTask::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<HrLetter, $this> */
    public function hrLetters(): HasMany
    {
        return $this->hasMany(HrLetter::class);
    }

    /** @return HasMany<HrRating, $this> Final performance ratings, one per year. */
    public function hrRatings(): HasMany
    {
        return $this->hasMany(HrRating::class);
    }

    /** @return HasMany<HrAppraisal, $this> */
    public function hrAppraisals(): HasMany
    {
        return $this->hasMany(HrAppraisal::class);
    }

    /** @return HasMany<LeaveAdjustment, $this> */
    public function leaveAdjustments(): HasMany
    {
        return $this->hasMany(LeaveAdjustment::class);
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** Comp-off credit asked for by working on a weekend day or public holiday. @return HasMany<HrCompOffCredit, $this> */
    public function compOffCredits(): HasMany
    {
        return $this->hasMany(HrCompOffCredit::class);
    }

    /** @return HasOne<StaffProfile, $this> */
    public function staffProfile(): HasOne
    {
        return $this->hasOne(StaffProfile::class);
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->getRawOriginal('two_factor_secret') !== null;
    }

    public function hasCompletedSetup(): bool
    {
        return $this->getRawOriginal('password') !== null && $this->hasTwoFactorEnabled();
    }
}
