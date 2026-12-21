<?php

namespace App\Hr\Exits;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Models\EmployeeProfile;
use App\Models\HrSeparation;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\TeamActionDenied;
use App\Team\TeamMembers;
use Carbon\CarbonImmutable;

/**
 * Removing access after the last working day. Off unless HR turns `hr_exit_auto_disable` on. When on, each night the
 * account of anyone whose last working day has passed is disabled the way the Staff accounts page does it (sessions ended,
 * signed out), it is audited and HR is told. Administrator accounts are
 * left alone, as on the Staff accounts page.
 */
final class AccessRemoval
{
    public function __construct(
        private readonly ExitRules $rules,
        private readonly TeamMembers $team,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The active people whose last working day is before the given day and whose exit was accepted or approved on the
     * Resignation & exit page. A leaving date typed on a staff file or uploaded alone never disables an account.
     *
     * @return list<EmployeeProfile>
     */
    public function due(CarbonImmutable $today): array
    {
        return EmployeeProfile::query()
            ->whereNotNull('left_on')
            ->whereDate('left_on', '<', $today->toDateString())
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('hr_separations')
                ->whereColumn('hr_separations.user_id', 'employee_profiles.user_id')
                ->where('hr_separations.status', HrSeparation::ACCEPTED)
                ->whereDate('hr_separations.last_working_day', '<', $today->toDateString()))
            ->with('user')
            ->get()
            ->all();
    }

    /** @return int The number of accounts disabled. */
    public function run(CarbonImmutable $today): int
    {
        if (! $this->rules->autoDisable()) {
            return 0;
        }

        $disabled = 0;

        foreach ($this->due($today) as $profile) {
            $person = $profile->user;
            $person->setRelation('employeeProfile', $profile);
            $actor = $this->onBehalfOf($person);

            if ($actor === null) {
                continue;
            }

            try {
                $summary = $this->team->disable($person, $actor);
            } catch (TeamActionDenied) {
                continue;
            }

            $this->audit->record('hr_exit_account_disabled', null, 'user', $person->id, null, [
                'left_on' => $profile->left_on->toDateString(),
                'automatic' => true,
                'on_behalf_of' => $actor->id,
            ] + $summary);

            foreach ($this->access->hrPeople(about: $person)->where('id', '!=', $person->id) as $member) {
                $member->notify(new HrNotice(
                    HrNotice::EXIT_ACCOUNT_DISABLED,
                    $person->name.'\'s account was disabled',
                    'Their last working day was '.$profile->left_on->format('j M Y').'. They can no longer sign in.',
                    route('hr.exits.index').'#access',
                ));
            }

            $disabled++;
        }

        return $disabled;
    }

    /**
     * The Staff accounts page records who disabled an account: here the person in HR who agreed the last working day, or
     * failing that anyone looking after HR.
     */
    private function onBehalfOf(User $person): ?User
    {
        $decider = HrSeparation::query()->where('user_id', $person->id)->where('status', HrSeparation::ACCEPTED)->latest('id')->first()?->decider;

        if ($decider !== null && $decider->is_active && $decider->id !== $person->id) {
            return $decider;
        }

        return $this->access->hrPeople(true, about: $person)->firstWhere('id', '!=', $person->id);
    }
}
