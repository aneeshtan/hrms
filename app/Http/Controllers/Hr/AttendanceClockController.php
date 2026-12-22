<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Attendance\ClockIn;
use App\Hr\Attendance\ClockSites;
use App\Hr\Attendance\OvertimeRates;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\OwnRecord;
use App\Http\Controllers\Controller;
use App\Models\HrClockPunch;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Clock-in from the phone on the Attendance page, and the rules HR keeps beside it: where each company's site is and
 * how far around it clock-in is accepted, who may clock in from anywhere, and the overtime rates by kind of day.
 */
class AttendanceClockController extends Controller
{
    public function __construct(
        private readonly ClockIn $clock,
        private readonly ClockSites $sites,
        private readonly OvertimeRates $rates,
        private readonly HrAccess $access,
        private readonly OwnRecord $ownRecord,
    ) {}

    /** The person clocks in or out. Answers the page's script in JSON, or a plain form with a redirect. */
    public function punch(Request $request): JsonResponse|RedirectResponse
    {
        $input = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'client_time' => ['nullable', 'integer'],
        ]);

        try {
            $punch = $this->clock->punch($request->user(), $input);
        } catch (LeaveDenied $denied) {
            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $denied->getMessage()], 422)
                : redirect()->to(route('hr.attendance.index').'#clock')->with('hr_error', $denied->getMessage());
        }

        $message = ($punch->direction === HrClockPunch::IN ? 'Clocked in at ' : 'Clocked out at ').substr($punch->local_time, 0, 5).'.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'message' => $message, 'next' => $punch->direction === HrClockPunch::IN ? HrClockPunch::OUT : HrClockPunch::IN])
            : redirect()->to(route('hr.attendance.index').'#clock')->with('hr_status', $message);
    }

    /** HR of a company turns clock-in on or off and sets its boundary. */
    public function saveSite(Request $request, HrCompany $company): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'anywhere' => ['nullable', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:'.ClockSites::MIN_RADIUS, 'max:'.ClockSites::MAX_RADIUS],
        ]);
        $input['enabled'] = $request->boolean('enabled');
        $input['anywhere'] = $request->boolean('anywhere');

        try {
            $this->sites->save($company, $input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('clock-rules')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('clock-rules')->with('hr_status', 'Clock-in for '.$company->name.' is '.($input['enabled'] ? 'on' : 'off').'.');
    }

    /** HR lets one person clock in from anywhere, or takes it back. Never on their own record (OwnRecord). */
    public function setAnywhere(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->access->authorizePerson($request->user(), $member);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return $this->back('clock-rules')->with('hr_error', OwnRecord::REFUSED);
        }

        $this->sites->setAnywhere($member, $request->boolean('anywhere'), $request->user());

        return $this->back('clock-rules')->with('hr_status', $member->name.($request->boolean('anywhere') ? ' may clock in from anywhere.' : ' clocks in only inside the site boundary.'));
    }

    /** HR of a company saves its overtime rates, or clears them so one rate pays all overtime again. */
    public function saveRates(Request $request, HrCompany $company): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'clear' => ['nullable', 'boolean'],
            'rates' => ['nullable', 'array'],
            'rates.*' => ['nullable', 'numeric', 'min:1', 'max:5'],
        ]);

        try {
            $this->rates->save($company, $request->boolean('clear') ? null : (array) ($input['rates'] ?? []), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('clock-rules')->with('hr_error', $denied->getMessage());
        }

        return $this->back('clock-rules')->with('hr_status', $request->boolean('clear') ? 'Overtime of '.$company->name.' is paid at one rate again.' : 'Overtime rates of '.$company->name.' are saved.');
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.attendance.index').'#'.$anchor);
    }
}
