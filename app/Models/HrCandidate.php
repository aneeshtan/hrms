<?php

namespace App\Models;

use App\Casts\Vaulted;
use Database\Factories\HrCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Someone HR is considering for a job. Their phone number is encrypted and their CV is kept in the private document
 * store.
 *
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $source
 * @property int|null $referred_by
 * @property int|null $created_by
 */
class HrCandidate extends Model
{
    /** @use HasFactory<HrCandidateFactory> */
    use HasFactory;

    public const SOURCES = ['referral' => 'Referral', 'job_board' => 'Job board', 'agency' => 'Agency', 'direct' => 'Direct', 'internal' => 'Internal'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'phone' => Vaulted::class,
            'referred_by' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? $this->source;
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    /** @return HasMany<HrApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(HrApplication::class, 'candidate_id');
    }

    /** The CV, newest first. @return MorphMany<Document, $this> */
    public function cvs(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable')->where('category', 'hr_candidate')->latest();
    }
}
