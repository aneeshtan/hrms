<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\OwnRecord;
use App\Models\EmployeeProfile;
use App\Models\HrGrade;
use App\Models\HrJobDescription;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Support\Facades\Gate;

/**
 * Job evaluation by points: a library of job descriptions, each scored on factors HR can edit (knowledge, problem
 * solving, accountability, communication, working conditions), whose total suggests a grade through bands of points
 * HR sets. A person can be given a job description on their file.
 */
final class JobEvaluation
{
    public const SETTING_FACTORS = 'hr_job_factors';

    public const SETTING_BANDS = 'hr_job_grade_bands';

    public const MAX_BANDS = 20;

    /** @var array<string, array{label: string, max: int}> */
    public const DEFAULT_FACTORS = [
        'knowledge' => ['label' => 'Knowledge', 'max' => 200],
        'problem_solving' => ['label' => 'Problem solving', 'max' => 200],
        'accountability' => ['label' => 'Accountability', 'max' => 200],
        'communication' => ['label' => 'Communication', 'max' => 100],
        'working_conditions' => ['label' => 'Working conditions', 'max' => 50],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SettingsStore $settings,
        private readonly OwnRecord $ownRecord,
        private readonly HrAccess $access,
    ) {}

    /** @return array<string, array{label: string, max: int}> */
    public function factors(): array
    {
        $factors = self::DEFAULT_FACTORS;

        foreach ((array) $this->settings->get(self::SETTING_FACTORS, []) as $key => $factor) {
            if (isset($factors[$key]) && is_array($factor)) {
                $factors[$key] = ['label' => (string) ($factor['label'] ?? $factors[$key]['label']), 'max' => max(0, min(1000, (int) ($factor['max'] ?? $factors[$key]['max'])))];
            }
        }

        return $factors;
    }

    /**
     * The bands of points that suggest a grade, lowest first.
     *
     * @return list<array{from: int, grade_id: int}>
     */
    public function bands(): array
    {
        $bands = array_values(array_filter((array) $this->settings->get(self::SETTING_BANDS, []), fn ($band): bool => is_array($band) && isset($band['from'], $band['grade_id'])));
        usort($bands, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        return array_map(fn (array $band): array => ['from' => (int) $band['from'], 'grade_id' => (int) $band['grade_id']], $bands);
    }

    /**
     * @param  array<string, array{label?: string|null, max?: int|string|null}>  $factors
     * @param  list<array{from?: int|string|null, grade_id?: int|string|null}>  $bands
     */
    public function saveSettings(array $factors, array $bands, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $clean = [];

        foreach (self::DEFAULT_FACTORS as $key => $default) {
            $label = trim((string) ($factors[$key]['label'] ?? ''));
            $clean[$key] = ['label' => $label === '' ? $default['label'] : mb_substr($label, 0, 60), 'max' => max(0, min(1000, (int) ($factors[$key]['max'] ?? $default['max'])))];
        }

        $kept = [];

        foreach (array_slice($bands, 0, self::MAX_BANDS) as $band) {
            if (($band['from'] ?? '') !== '' && $band['from'] !== null && ! empty($band['grade_id']) && HrGrade::query()->whereKey((int) $band['grade_id'])->exists()) {
                $kept[] = ['from' => max(0, (int) $band['from']), 'grade_id' => (int) $band['grade_id']];
            }
        }

        $this->settings->set(self::SETTING_FACTORS, $clean, $actor);
        $this->settings->set(self::SETTING_BANDS, $kept, $actor);
    }

    /** The grade the points suggest: the highest band they reach. */
    public function gradeFor(int $points): ?int
    {
        $found = null;

        foreach ($this->bands() as $band) {
            if ($points >= $band['from']) {
                $found = $band['grade_id'];
            }
        }

        return $found;
    }

    /**
     * Saves a job description with its scores. Each score is held between 0 and its factor's maximum. The grade the
     * points suggest is used unless HR chose one.
     *
     * @param  array{title: string, department_id?: int|null, body?: string|null, scores?: array<string, int|string|null>, suggested_grade_id?: int|null}  $input
     */
    public function save(?HrJobDescription $description, array $input, User $actor): HrJobDescription
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $scores = [];

        foreach ($this->factors() as $key => $factor) {
            $scores[$key] = max(0, min($factor['max'], (int) ($input['scores'][$key] ?? 0)));
        }

        $points = array_sum($scores);
        $description ??= new HrJobDescription(['created_by' => $actor->id]);
        $description->fill([
            'title' => $input['title'],
            'department_id' => ($input['department_id'] ?? null) ?: null,
            'body' => ($input['body'] ?? null) ?: null,
            'scores' => $scores,
            'points' => $points,
            'suggested_grade_id' => ($input['suggested_grade_id'] ?? null) ?: $this->gradeFor($points),
        ])->save();

        $this->audit->record('hr_job_description_saved', $actor, 'hr_job_description', $description->id, null, ['title' => $description->title, 'points' => $points, 'suggested_grade_id' => $description->suggested_grade_id]);

        return $description;
    }

    /** Gives a person a job description, or takes it away. HR only, on their own file only before launch. */
    public function assign(User $person, ?HrJobDescription $description, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizePerson($actor, $person);

        if (! $this->ownRecord->mayKeep($actor, $person)) {
            throw new LeaveDenied('Someone else in HR, or an administrator, changes your own job description.');
        }

        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $before = $profile->jd_id;
        $profile->jd_id = $description?->id;
        $profile->save();

        $this->audit->record('employee_job_description_assigned', $actor, 'user', $person->id, ['jd_id' => $before], ['jd_id' => $description?->id]);
    }
}
