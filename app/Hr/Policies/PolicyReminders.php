<?php

namespace App\Hr\Policies;

use App\Models\EmployeeProfile;
use App\Models\HrPolicy;
use App\Models\HrPolicyReminder;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The daily policy reminders, in the bell. A new joiner is told once that their policy pack is ready. After that a
 * person is reminded every seven days about each important policy they have not signed and each yearly policy whose
 * signature has run out. The day of the last reminder is kept per person and policy, so nothing repeats within a week.
 */
final class PolicyReminders
{
    public const EVERY_DAYS = 7;

    public const JOINER_DAYS = 14;

    /** How many people are checked at a time. */
    private const CHUNK = 500;

    public function __construct(private readonly PolicyLibrary $library) {}

    /** @return int How many people were told. */
    public function send(CarbonImmutable $today): int
    {
        $told = 0;

        Departments::staff(User::query())->with('department:id,name')->chunkById(self::CHUNK, function (Collection $staff) use ($today, &$told): void {
            $told += $this->sendTo($staff, $today);
        });

        return $told;
    }

    /**
     * The reminders for one chunk of staff.
     *
     * @param  Collection<int, User>  $staff
     */
    private function sendTo(Collection $staff, CarbonImmutable $today): int
    {
        $waiting = $this->library->waitingFor($staff);
        $ids = $staff->pluck('id')->all();

        $joiners = EmployeeProfile::query()
            ->whereIn('user_id', $ids)
            ->whereDate('joined_on', '>=', $today->subDays(self::JOINER_DAYS)->toDateString())
            ->whereDate('joined_on', '<=', $today->toDateString())
            ->pluck('user_id')->flip();
        $packTold = DB::table('hr_policy_pack_notices')->whereIn('user_id', $ids)->pluck('user_id')->flip();

        $reminded = [];
        foreach (HrPolicyReminder::query()->whereIn('user_id', $ids)->get() as $reminder) {
            $reminded[$reminder->user_id][$reminder->hr_policy_id] = $reminder->last_reminded_on;
        }

        $told = 0;
        $repeatFrom = $today->subDays(self::EVERY_DAYS);

        foreach ($staff as $person) {
            $entries = collect($waiting[$person->id] ?? []);

            if ($entries->isEmpty()) {
                continue;
            }

            if ($joiners->has($person->id) && ! $packTold->has($person->id)) {
                if (DB::table('hr_policy_pack_notices')->insertOrIgnore(['user_id' => $person->id, 'told_on' => $today->toDateString(), 'created_at' => now(), 'updated_at' => now()]) === 1) {
                    $count = $entries->count();
                    $this->library->tell($person, $entries->pluck('policy'), HrNotice::POLICY_PACK, 'Your policy pack is ready to read and sign ('.$count.' '.($count === 1 ? 'policy' : 'policies').')');
                    $told++;
                }

                continue;
            }

            $due = $entries
                ->filter(fn (array $entry): bool => $entry['policy']->important || $entry['lapsed'])
                ->filter(function (array $entry) use ($reminded, $person, $repeatFrom): bool {
                    $last = $reminded[$person->id][$entry['policy']->id] ?? null;

                    return $last === null || $last->lte($repeatFrom);
                })
                ->map(fn (array $entry): HrPolicy => $entry['policy'])
                ->values();

            if ($due->isNotEmpty()) {
                $this->library->tell($person, $due);
                $told++;
            }
        }

        return $told;
    }
}
