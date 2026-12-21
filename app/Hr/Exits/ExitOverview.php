<?php

namespace App\Hr\Exits;

use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Models\HrSeparation;
use App\Models\User;
use App\Team\Departments;

/**
 * What the Resignation & exit tab of HR requests shows a person: their own resignation, their team's, and for HR the
 * exits in progress and the exit settings.
 */
final class ExitOverview
{
    public function __construct(
        private readonly Separations $separations,
        private readonly ExitRules $rules,
        private readonly HrAccess $access,
        private readonly Organisation $organisation,
        private readonly AccessRemoval $removal,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $managesHr = $this->access->manages($user);

        // A person sees only their own resignations here: never a termination, in preparation or approved.
        $mine = HrSeparation::query()->where('user_id', $user->id)->where('kind', HrSeparation::RESIGNATION)
            ->with('acknowledger:id,name')->latest('id')->limit(10)->get();

        $team = HrSeparation::query()->where('kind', HrSeparation::RESIGNATION)
            ->whereIn('status', [HrSeparation::SUBMITTED, HrSeparation::ACKNOWLEDGED, HrSeparation::ACCEPTED])
            ->whereHas('user', fn ($q) => $q->where('reports_to_id', $user->id))
            ->with('user:id,name')->latest('id')->limit(50)->get();

        $data = [
            'managesHr' => $managesHr,
            'mine' => $mine,
            'openResignation' => $mine->first(fn (HrSeparation $separation): bool => $separation->isOpen()),
            'notice' => $this->separations->notice($user),
            'team' => $team,
            'today' => LeaveDesk::today(),
        ];

        if ($managesHr) {
            $scope = $this->access->managed($user);
            $data += [
                'open' => $scope->constrainByUser(HrSeparation::query())->whereIn('status', HrSeparation::OPEN)->where('user_id', '!=', $user->id)
                    ->with('user:id,name,reports_to_id', 'creator:id,name', 'settlement:id,hr_separation_id,status')
                    ->orderByRaw('last_working_day is null desc')->orderBy('last_working_day')->orderBy('id')->paginate(50, ['*'], 'open')->withQueryString(),
                'closed' => $scope->constrainByUser(HrSeparation::query())->whereIn('status', [HrSeparation::WITHDRAWN, HrSeparation::CANCELLED])->where('user_id', '!=', $user->id)
                    ->with('user:id,name')->latest('id')->limit(20)->get(),
                'staff' => $scope->constrainUsers(Departments::staff(User::query()))->where('id', '!=', $user->id)->orderBy('name')->get(['id', 'name']),
                'reasons' => $this->separations->exitReasons(),
                'ruleSets' => $this->rules->all(),
                'noticeOverrides' => $this->rules->noticeOverrides(),
                'companies' => $this->organisation->companies(),
                'managesGroup' => $this->access->managesGroup($user),
                'autoDisable' => $this->rules->autoDisable(),
                'overdueAccounts' => count(array_filter($this->removal->due(LeaveDesk::today()), fn ($profile): bool => $scope->coversCompany($profile->company_id))),
            ];
        }

        return $data;
    }

    /** How many resignations wait for this person: their team's to acknowledge, and for HR the ones to accept. */
    public function waitingCount(User $user): int
    {
        $team = HrSeparation::query()->where('kind', HrSeparation::RESIGNATION)->where('status', HrSeparation::SUBMITTED)
            ->whereHas('user', fn ($q) => $q->where('reports_to_id', $user->id))->count();

        return $team + ($this->access->manages($user)
            ? $this->access->managed($user)->constrainByUser(HrSeparation::query())->where('kind', HrSeparation::RESIGNATION)->where('status', HrSeparation::ACKNOWLEDGED)->where('user_id', '!=', $user->id)->count()
            : 0);
    }
}
