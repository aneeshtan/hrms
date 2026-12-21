<?php

namespace App\Hr\Learning;

use App\Audit\AuditLogger;
use App\Models\EmployeeProfile;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who has to take which course, and the reminders, run daily and when HR publishes a course. A published mandatory
 * course is given to everyone it is addressed to, due 30 days later. A Day-1 course is given to each new joiner
 * (joined in the last 7 days), due 7 days after their joining date. A course with a renewal period is given again
 * once the last completion is older than that many months. People are told in the bell; an overdue course is
 * reminded at most once every 7 days per person and course.
 */
final class Assignments
{
    public const DUE_DAYS = 30;

    public const JOINER_DAYS = 7;

    public const REMIND_EVERY_DAYS = 7;

    public function __construct(
        private readonly Courses $courses,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{assigned: int, reminded: int} */
    public function run(CarbonImmutable $today): array
    {
        $assigned = 0;

        foreach (HrCourse::query()->where('status', HrCourse::PUBLISHED)->orderBy('id')->get() as $course) {
            $assigned += $this->assign($course, $today);
        }

        return ['assigned' => $assigned, 'reminded' => $this->remindOverdue($today)];
    }

    /** Gives one published course to everyone who should have it now. @return int How many people were given it. */
    public function assign(HrCourse $course, CarbonImmutable $today): int
    {
        if (! $course->isPublished() || ! $course->isAssigned()) {
            return 0;
        }

        $people = $this->courses->audienceOf($course);
        if ($people->isEmpty()) {
            return 0;
        }

        $latest = HrCourseEnrolment::query()->where('hr_course_id', $course->id)->whereIn('user_id', $people->pluck('id')->all())
            ->orderBy('id')->get()->keyBy('user_id');
        $joined = $course->day_one ? $this->joiners($people, $today) : [];
        $renewFrom = $course->renew_months === null ? null : $today->subMonthsNoOverflow($course->renew_months);
        $given = 0;

        foreach ($people as $person) {
            $last = $latest->get($person->id);
            [$source, $due] = match (true) {
                $last === null && isset($joined[$person->id]) => ['day_one', $joined[$person->id]->addDays(self::JOINER_DAYS)],
                $last === null && $course->mandatory => ['mandatory', $today->addDays(self::DUE_DAYS)],
                $last !== null && $last->isDone() && $renewFrom !== null && $last->completed_at->lt($renewFrom) => ['renewal', $today->addDays(self::DUE_DAYS)],
                default => [null, null],
            };

            if ($source === null) {
                continue;
            }

            $enrolment = HrCourseEnrolment::query()->create([
                'hr_course_id' => $course->id,
                'user_id' => $person->id,
                'source' => $source,
                'assigned_on' => $today->toDateString(),
                'due_on' => $due->toDateString(),
                'last_reminded_on' => $today->toDateString(),
            ]);

            $person->notify(new HrNotice(
                HrNotice::COURSE_ASSIGNED,
                ($source === 'renewal' ? 'Time to renew: ' : 'New course for you: ').$course->title,
                'Complete it by '.$due->format('j M Y').' on the Learning page.',
                route('hr.learning.courses.show', $course),
            ));
            $this->audit->record('hr_course_assigned', null, 'hr_course', $course->id, null, ['enrolment_id' => $enrolment->id, 'user_id' => $person->id, 'source' => $source, 'due_on' => $due->toDateString()]);
            $given++;
        }

        return $given;
    }

    /** Reminds each person about each overdue course, at most once every 7 days. @return int How many reminders. */
    public function remindOverdue(CarbonImmutable $today): int
    {
        $repeatFrom = $today->subDays(self::REMIND_EVERY_DAYS)->toDateString();

        $overdue = HrCourseEnrolment::query()
            ->whereNull('completed_at')
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<', $today->toDateString())
            ->whereIn('user_id', Departments::staff(User::query())->select('id'))
            ->whereHas('course', fn ($courses) => $courses->where('status', HrCourse::PUBLISHED))
            ->where(fn ($query) => $query->whereNull('last_reminded_on')->orWhereDate('last_reminded_on', '<=', $repeatFrom))
            ->with('course:id,title', 'user')
            ->get();

        foreach ($overdue as $enrolment) {
            $enrolment->user?->notify(new HrNotice(
                HrNotice::COURSE_OVERDUE,
                $enrolment->course->title.' is overdue',
                'It was due on '.$enrolment->due_on->format('j M Y').'. Complete it on the Learning page.',
                route('hr.learning.courses.show', $enrolment->hr_course_id),
            ));
            $enrolment->update(['last_reminded_on' => $today->toDateString()]);
        }

        return $overdue->count();
    }

    /**
     * The people who joined in the last 7 days, with their joining date.
     *
     * @param  Collection<int, User>  $people
     * @return array<int, CarbonImmutable>
     */
    private function joiners(Collection $people, CarbonImmutable $today): array
    {
        return EmployeeProfile::query()
            ->whereIn('user_id', $people->pluck('id')->all())
            ->whereNotNull('joined_on')
            ->whereDate('joined_on', '>=', $today->subDays(self::JOINER_DAYS)->toDateString())
            ->whereDate('joined_on', '<=', $today->toDateString())
            ->get(['user_id', 'joined_on'])
            ->mapWithKeys(fn (EmployeeProfile $profile): array => [$profile->user_id => CarbonImmutable::parse($profile->joined_on->toDateString(), 'UTC')])
            ->all();
    }
}
