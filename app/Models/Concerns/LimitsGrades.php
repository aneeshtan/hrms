<?php

namespace App\Models\Concerns;

/**
 * A limit on grades: the ones listed are the ones it is for, or the ones it is not for when `grades_excluded` is on.
 * No grade listed means every grade.
 *
 * @property list<int>|null $grade_ids
 * @property bool $grades_excluded
 */
trait LimitsGrades
{
    protected function initializeLimitsGrades(): void
    {
        $this->mergeCasts(['grade_ids' => 'array', 'grades_excluded' => 'boolean']);
    }

    public function limitsGrades(): bool
    {
        return ($this->grade_ids ?? []) !== [];
    }

    /** Whether the limit lets in someone on this grade. Someone with no grade is only left out of a "these grades" list. */
    public function coversGrade(?int $gradeId): bool
    {
        return ! $this->limitsGrades() || in_array($gradeId, $this->grade_ids, true) !== $this->grades_excluded;
    }

    /**
     * The limit in words, or null when there is none.
     *
     * @param  array<int, string>  $names  Grade names by id.
     */
    public function gradesText(array $names): ?string
    {
        return $this->limitsGrades()
            ? ($this->grades_excluded ? 'every grade except ' : '').collect($this->grade_ids)->map(fn (int $id): string => $names[$id] ?? 'Grade #'.$id)->join(', ', ' and ')
            : null;
    }
}
