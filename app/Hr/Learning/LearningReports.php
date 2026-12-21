<?php

namespace App\Hr\Learning;

use App\Hr\Access\Scope;
use App\Models\HrCourse;
use App\Models\HrCourseAttempt;
use App\Models\HrCourseEnrolment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * HR's view of learning: completion by course and by department, who is overdue, and how often each quiz is passed.
 * Only the latest enrolment of each person on each course counts, so a renewal does not double anyone. Quiz answers
 * are never shown, only scores and pass rates. HR sees only the learners it looks after.
 */
final class LearningReports
{
    /**
     * @return array{
     *     byCourse: list<array{course: HrCourse, assigned: int, done: int, in_progress: int, overdue: int, percent: int}>,
     *     byDepartment: list<array{department: string, assigned: int, done: int, overdue: int, percent: int}>,
     *     overdue: list<array{enrolment: HrCourseEnrolment, days: int}>,
     *     quiz: list<array{course: HrCourse, attempts: int, passed_attempts: int, rate: int, average: int, people_passed: int}>
     * }
     */
    public function build(CarbonImmutable $today, ?Scope $learners = null): array
    {
        $learners ??= Scope::everyone();
        $courses = HrCourse::query()->orderBy('title')->get()->keyBy('id');
        $latest = $this->latestEnrolments(null, $learners);

        $byCourse = [];
        foreach ($courses as $course) {
            $rows = $latest->where('hr_course_id', $course->id);
            if ($rows->isEmpty()) {
                continue;
            }

            $done = $rows->filter(fn (HrCourseEnrolment $row): bool => $row->isDone())->count();
            $byCourse[] = [
                'course' => $course,
                'assigned' => $rows->count(),
                'done' => $done,
                'in_progress' => $rows->filter(fn (HrCourseEnrolment $row): bool => $row->state($today) === 'in_progress')->count(),
                'overdue' => $rows->filter(fn (HrCourseEnrolment $row): bool => $row->isOverdue($today))->count(),
                'percent' => (int) round($done * 100 / $rows->count()),
            ];
        }

        $byDepartment = $latest->groupBy(fn (HrCourseEnrolment $row): string => $row->user?->department?->name ?? 'No department')
            ->map(function (Collection $rows, string $department) use ($today): array {
                $done = $rows->filter(fn (HrCourseEnrolment $row): bool => $row->isDone())->count();

                return [
                    'department' => $department,
                    'assigned' => $rows->count(),
                    'done' => $done,
                    'overdue' => $rows->filter(fn (HrCourseEnrolment $row): bool => $row->isOverdue($today))->count(),
                    'percent' => (int) round($done * 100 / $rows->count()),
                ];
            })->sortBy('department')->values()->all();

        $overdue = $latest->filter(fn (HrCourseEnrolment $row): bool => $row->isOverdue($today))
            ->sortBy(fn (HrCourseEnrolment $row): string => $row->due_on->toDateString())
            ->map(fn (HrCourseEnrolment $row): array => ['enrolment' => $row, 'days' => (int) $row->due_on->diffInDays($today)])
            ->values()->all();

        $quiz = [];
        $attempts = $learners->constrainByUser(HrCourseAttempt::query()->whereNotNull('submitted_at'))->get(['hr_course_id', 'user_id', 'score_percent', 'passed'])->groupBy('hr_course_id');
        foreach ($courses as $course) {
            $rows = $attempts->get($course->id);
            if ($rows === null || $rows->isEmpty()) {
                continue;
            }

            $passed = $rows->where('passed', true);
            $quiz[] = [
                'course' => $course,
                'attempts' => $rows->count(),
                'passed_attempts' => $passed->count(),
                'rate' => (int) round($passed->count() * 100 / $rows->count()),
                'average' => (int) round((float) $rows->avg('score_percent')),
                'people_passed' => $passed->pluck('user_id')->unique()->count(),
            ];
        }

        return ['byCourse' => $byCourse, 'byDepartment' => $byDepartment, 'overdue' => $overdue, 'quiz' => $quiz];
    }

    /**
     * A manager's direct reports and their courses: status and dates only, never answers or scores.
     *
     * @return Collection<int, HrCourseEnrolment>
     */
    public function team(User $manager): Collection
    {
        $reports = User::query()->where('reports_to_id', $manager->id)->where('is_active', true)->pluck('id')->all();

        return $reports === [] ? collect() : $this->latestEnrolments($reports)
            ->sortBy(fn (HrCourseEnrolment $row): string => ($row->user?->name ?? '').'|'.($row->course?->title ?? ''))->values();
    }

    /**
     * The latest enrolment of each person on each course, for active staff.
     *
     * @param  list<int>|null  $userIds
     * @return Collection<int, HrCourseEnrolment>
     */
    private function latestEnrolments(?array $userIds = null, ?Scope $learners = null): Collection
    {
        $latestIds = ($learners ?? Scope::everyone())->constrainByUser(HrCourseEnrolment::query()->toBase())
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->groupBy('hr_course_id', 'user_id')
            ->selectRaw('max(id) as id')
            ->pluck('id')->all();

        return HrCourseEnrolment::query()->whereIn('id', $latestIds)
            ->whereHas('user', fn ($users) => $users->where('is_active', true))
            ->with(['user:id,name,department_id', 'user.department:id,name', 'course:id,title,status'])
            ->get();
    }
}
