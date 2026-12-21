<?php

namespace App\Hr\Performance;

use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;

/**
 * Daily reminders for outstanding appraisal steps: 7, 3 and 1 days before each due date of the open cycle's phase,
 * once each. A manager with several people waiting gets one notice listing them. Calibration reminders at HR's level
 * go to the HR people who look after each person. Appraisals are read in chunks with their managers worked out
 * together, so a large cycle does not ask the database once per person.
 */
final class AppraisalReminders
{
    public const DAYS_BEFORE = [7, 3, 1];

    public function __construct(
        private readonly PerformanceAccess $access,
    ) {}

    /** @return int How many notices were sent. */
    public function send(CarbonImmutable $today): int
    {
        $sent = 0;

        $cycles = HrAppraisalCycle::query()->whereNotIn('status', [HrAppraisalCycle::DRAFT, HrAppraisalCycle::CLOSED])->get();

        foreach ($cycles as $cycle) {
            $sent += $this->sendFor($cycle, $today);
        }

        return $sent;
    }

    private function sendFor(HrAppraisalCycle $cycle, CarbonImmutable $today): int
    {
        /** @var array<string, array{user: User, step: string, days: int, names: list<string>, url: string}> $outstanding */
        $outstanding = [];
        $cycle->appraisals()->with(['user.employeeProfile', 'goals', 'calibrationSteps'])->chunkById(500, function ($appraisals) use ($cycle, $today, &$outstanding): void {
            $this->access->preloadChains($appraisals->pluck('user'));

            foreach ($appraisals as $appraisal) {
                if (! $appraisal->user->is_active) {
                    continue;
                }

                $marks = $appraisal->reminders_sent ?? [];

                foreach ($this->steps($cycle, $appraisal) as [$step, $due, $recipients]) {
                    $days = $due === null ? null : (int) $today->diffInDays($due, false);

                    if ($days === null || ! in_array($days, self::DAYS_BEFORE, true) || in_array($step.':'.$days, $marks, true)) {
                        continue;
                    }

                    foreach ($recipients as $recipient) {
                        $key = $recipient->id.':'.$step;
                        $outstanding[$key] ??= ['user' => $recipient, 'step' => $step, 'days' => $days, 'names' => [], 'url' => $recipient->id === $appraisal->user_id ? route('hr.performance.show', $appraisal) : route('hr.performance.index').'#team'];
                        $outstanding[$key]['names'][] = $appraisal->user->name;
                    }

                    $marks[] = $step.':'.$days;
                }

                if ($marks !== ($appraisal->reminders_sent ?? [])) {
                    $appraisal->update(['reminders_sent' => $marks]);
                }
            }
        });

        foreach ($outstanding as $notice) {
            $own = $notice['names'] === [$notice['user']->name] && in_array($notice['step'], ['goals', 'check_in', 'self'], true);
            $when = $notice['days'] === 1 ? 'tomorrow' : 'in '.$notice['days'].' days';
            $notice['user']->notify(new HrNotice(
                HrNotice::APPRAISAL_REMINDER,
                $this->title($notice['step']).' due '.$when,
                $own ? 'This step of your appraisal is still open.' : 'Still waiting: '.implode(', ', $notice['names']).'.',
                $notice['url'],
            ));
        }

        return count($outstanding);
    }

    /**
     * The open steps of an appraisal in its cycle's phase: step key, due date and who must act.
     *
     * @return list<array{0: string, 1: CarbonImmutable|null, 2: list<User>}>
     */
    private function steps(HrAppraisalCycle $cycle, HrAppraisal $appraisal): array
    {
        $person = $appraisal->user;
        $manager = $this->access->chain($person)['manager'];
        $managers = $manager === null ? [] : [$manager];
        $steps = [];

        switch ($cycle->status) {
            case HrAppraisalCycle::GOAL_SETTING:
                if (in_array($appraisal->goals_status, [HrAppraisal::GOALS_DRAFT, HrAppraisal::GOALS_RETURNED], true)) {
                    $steps[] = ['goals', $cycle->goal_setting_to, [$person]];
                } elseif ($appraisal->goals_status === HrAppraisal::GOALS_SUBMITTED) {
                    $steps[] = ['goals_approval', $cycle->goal_setting_to, $managers];
                }
                break;
            case HrAppraisalCycle::MID_YEAR:
                if ($appraisal->goals->contains(fn ($goal): bool => $goal->mid_self_note === null)) {
                    $steps[] = ['check_in', $cycle->mid_year_to, [$person]];
                }
                if ($appraisal->goals->contains(fn ($goal): bool => $goal->mid_manager_note === null)) {
                    $steps[] = ['check_in_manager', $cycle->mid_year_to, $managers];
                }
                break;
            case HrAppraisalCycle::APPRAISAL:
                if ($appraisal->self_submitted_at === null) {
                    $steps[] = ['self', $cycle->self_due_on, [$person]];
                }
                if ($appraisal->manager_submitted_at === null) {
                    $steps[] = ['manager', $cycle->manager_due_on, $managers];
                }
                break;
            case HrAppraisalCycle::CALIBRATION:
                $level = $appraisal->calibration_level;
                if ($level !== null && array_key_exists($level, PerformanceAccess::LEVELS)) {
                    $steps[] = ['calibration_'.$level, $cycle->calibration_due_on, $this->access->calibrators($appraisal)->all()];
                }
                break;
        }

        return array_values(array_filter($steps, fn (array $step): bool => $step[2] !== []));
    }

    private function title(string $step): string
    {
        return match (true) {
            $step === 'goals' => 'Your goals are',
            $step === 'goals_approval' => 'Goal approval is',
            $step === 'check_in' => 'Your mid-year check-in is',
            $step === 'check_in_manager' => 'Mid-year check-in notes are',
            $step === 'self' => 'Your self rating is',
            $step === 'manager' => 'Manager ratings are',
            default => 'Calibration is',
        };
    }
}
