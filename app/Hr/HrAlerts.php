<?php

namespace App\Hr;

use App\Hr\Probation\Probations;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The daily HR warnings, in the bell: a staff document 60, 30 and 7 days from expiry and once it has expired, to the
 * person and HR; a probation ending within 14 days with no outcome recorded, to HR and the person's manager; a last
 * working day that has passed while the account is still active, to HR. Each warning is claimed on its record before it
 * is sent, so it goes out once.
 *
 * "HR" is the HR people who look after the person (their country, company or branch HR, or group HR), never everyone
 * doing HR. A kind of document whose alert days (Setup, Kinds of document) are fewer than 60 skips the warnings
 * before them. Records are read a chunk at a time.
 */
final class HrAlerts
{
    public const PROBATION_WARNING_DAYS = 14;

    private const CHUNK = 200;

    public function __construct(
        private readonly HrAccess $access,
        private readonly DocumentKinds $kinds,
        private readonly Probations $probationReviews,
    ) {}

    /** @return int The number of warnings raised (not the number of bells written). */
    public function send(CarbonImmutable $today): int
    {
        return $this->documents($today) + $this->probations($today) + $this->exits($today);
    }

    /**
     * The HR people told about a person, the person left out.
     *
     * @return Collection<int, User>
     */
    private function hrFor(User $person): Collection
    {
        return $this->access->hrPeople(about: $person)->where('id', '!=', $person->id)->values();
    }

    private function documents(CarbonImmutable $today): int
    {
        $raised = 0;
        $horizon = $today->addDays(max(EmployeeDocument::WARNING_DAYS))->toDateString();
        $countries = HrCompany::query()->pluck('country', 'id');

        EmployeeDocument::query()
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $horizon)
            ->with('user.employeeProfile')
            ->chunkById(self::CHUNK, function (Collection $documents) use ($today, $countries, &$raised): void {
                foreach ($documents as $document) {
                    $raised += $this->document($document, $today, $countries) ? 1 : 0;
                }
            });

        return $raised;
    }

    /**
     * @param  Collection<int, string>  $countries  Country by company id.
     */
    private function document(EmployeeDocument $document, CarbonImmutable $today, Collection $countries): bool
    {
        $stage = $document->stage($today);
        $person = $document->user;

        if ($stage === null || $stage === $document->alert_stage || $person === null || ! $person->is_active) {
            return false;
        }

        $country = $countries->get((int) $person->employeeProfile?->company_id);

        if (is_numeric($stage) && (int) $stage > $this->kinds->alertDays($document->kind->value, $country)) {
            return false;
        }

        $claimed = EmployeeDocument::query()->whereKey($document->id)
            ->where(fn ($q) => $q->whereNull('alert_stage')->orWhere('alert_stage', '!=', $stage))
            ->update(['alert_stage' => $stage]);

        if ($claimed === 0) {
            return false;
        }

        $expired = $stage === 'expired';
        $when = $document->expires_on->format('j M Y');
        $label = $this->kinds->label($document->kind);

        $person->notify(new HrNotice(
            HrNotice::DOCUMENT_EXPIRING,
            'Your '.lcfirst($label).($expired ? ' has expired' : ' expires on '.$when),
            $expired ? 'It expired on '.$when.'. Please renew it and give HR the new date.' : 'Please start the renewal and give HR the new date.',
            route('hr.index').'#documents',
        ));

        foreach ($this->hrFor($person) as $member) {
            $member->notify(new HrNotice(
                HrNotice::DOCUMENT_EXPIRING,
                $person->name.': '.lcfirst($label).($expired ? ' has expired' : ' expires on '.$when),
                $expired ? 'It expired on '.$when.'.' : $document->daysLeft($today).' days left.',
                route('hr.index').'#people',
            ));
        }

        return true;
    }

    private function probations(CarbonImmutable $today): int
    {
        $raised = 0;

        EmployeeProfile::query()
            ->whereNotNull('probation_ends_on')
            ->where(fn ($q) => $q->whereNull('probation_outcome')->orWhere('probation_outcome', 'extended'))
            ->whereNull('probation_alerted_on')
            ->whereDate('probation_ends_on', '<=', $today->addDays(self::PROBATION_WARNING_DAYS)->toDateString())
            ->with('user.reportsTo', 'user.employeeProfile')
            ->chunkById(self::CHUNK, function (Collection $profiles) use ($today, &$raised): void {
                foreach ($profiles as $profile) {
                    $raised += $this->probation($profile, $today) ? 1 : 0;
                }
            });

        return $raised;
    }

    private function probation(EmployeeProfile $profile, CarbonImmutable $today): bool
    {
        $person = $profile->user;

        if ($person === null || ! $person->is_active) {
            return false;
        }

        $claimed = EmployeeProfile::query()->whereKey($profile->id)->whereNull('probation_alerted_on')
            ->update(['probation_alerted_on' => $today->toDateString()]);

        if ($claimed === 0) {
            return false;
        }

        $recipients = $this->hrFor($person)->when($person->reportsTo?->is_active, fn (Collection $people) => $people->push($person->reportsTo))
            ->unique('id')
            ->where('id', '!=', $person->id);

        // The manager (or HR, when there is none) recommends on the review this opens; HR approves it.
        $review = $this->probationReviews->openFor($profile);

        foreach ($recipients as $recipient) {
            $recipient->notify(new HrNotice(
                HrNotice::PROBATION_ENDING,
                $person->name.': probation ends on '.$profile->probation_ends_on->format('j M Y'),
                'Recommend confirming, extending or not confirming; HR then approves it.',
                $review === null ? route('hr.index').'#people' : route('hr.movements.probation.show', $review),
            ));
        }

        return true;
    }

    /**
     * People whose last working day has passed while their account is still active. The account is never disabled
     * here: someone disables the account on the Staff accounts page.
     */
    private function exits(CarbonImmutable $today): int
    {
        $raised = 0;

        EmployeeProfile::query()
            ->whereNotNull('left_on')
            ->whereNull('exit_alerted_on')
            ->whereDate('left_on', '<', $today->toDateString())
            ->with('user.employeeProfile')
            ->chunkById(self::CHUNK, function (Collection $profiles) use ($today, &$raised): void {
                foreach ($profiles as $profile) {
                    $raised += $this->exit($profile, $today) ? 1 : 0;
                }
            });

        return $raised;
    }

    private function exit(EmployeeProfile $profile, CarbonImmutable $today): bool
    {
        $person = $profile->user;

        if ($person === null || ! $person->is_active) {
            return false;
        }

        $claimed = EmployeeProfile::query()->whereKey($profile->id)->whereNull('exit_alerted_on')
            ->update(['exit_alerted_on' => $today->toDateString()]);

        if ($claimed === 0) {
            return false;
        }

        foreach ($this->hrFor($person) as $member) {
            $member->notify(new HrNotice(
                HrNotice::EXIT_DUE,
                $person->name.': last working day was '.$profile->left_on->format('j M Y'),
                'Their account is still active. Disable it on the Staff accounts page and finish the exit checklist.',
                route('hr.index').'#attention',
            ));
        }

        return true;
    }
}
