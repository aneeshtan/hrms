<?php

namespace App\Hr\Hiring;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrApplication;
use App\Models\HrReferralReward;
use App\Models\HrRequisition;
use App\Models\User;
use App\Settings\SettingsStore;

/**
 * Referral rewards. When a referred candidate is hired, the referrer is owed a share of the gross profit paid on the
 * business they bring: the rate is kept from the rules of the day, and Finance or HR enters the amount later because
 * gross profit is not in HR's data. A hire who leaves within the clawback period loses the referrer the reward. HR and
 * the hiring manager are never paid for referring to their own requisition.
 */
final class Referrals
{
    public const SETTING = 'hr_referral_rules';

    public const DEFAULT_RATE = 2.0;

    public const DEFAULT_CLAWBACK_MONTHS = 6;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SettingsStore $settings,
    ) {}

    /** @return array{rate: float, clawback_months: int} */
    public function rules(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'rate' => (float) ($saved['rate'] ?? self::DEFAULT_RATE),
            'clawback_months' => (int) ($saved['clawback_months'] ?? self::DEFAULT_CLAWBACK_MONTHS),
        ];
    }

    public function saveRules(float $rate, int $clawbackMonths, User $actor): void
    {
        if (! $this->access->managesGroup($actor)) {
            throw new LeaveDenied('Only HR for the whole group changes the referral rules.');
        }

        $before = $this->rules();
        $this->settings->set(self::SETTING, ['rate' => round($rate, 2), 'clawback_months' => $clawbackMonths], $actor);
        $this->audit->record('hr_referral_rules_saved', $actor, 'setting', null, $before, $this->rules());
    }

    /** The requisition's HR, the requester and the hiring manager are not rewarded for referring to it. */
    public function isExcluded(User $referrer, HrRequisition $requisition): bool
    {
        return $this->access->managesCompany($referrer, $requisition->company_id)
            || in_array($referrer->id, [$requisition->requested_by, $requisition->hiring_manager_id], true);
    }

    /** Records the pending reward for a hired, referred candidate. Null when there is no reward to record. */
    public function recordFor(HrApplication $application, User $hired, User $actor): ?HrReferralReward
    {
        $referrer = $application->candidate?->referrer;
        $requisition = $application->requisition;

        if ($referrer === null || $requisition === null || $this->isExcluded($referrer, $requisition) || $application->referralReward()->exists()) {
            return null;
        }

        $rules = $this->rules();
        $reward = $application->referralReward()->create([
            'referrer_id' => $referrer->id,
            'hired_user_id' => $hired->id,
            'rate' => number_format($rules['rate'], 2, '.', ''),
            'clawback_months' => $rules['clawback_months'],
            'note' => $rules['rate'].'% of the gross profit paid',
            'status' => 'pending',
            'updated_by' => $actor->id,
        ]);

        $this->audit->record('hr_referral_reward_recorded', $actor, 'hr_referral_reward', $reward->id, null, [
            'referrer_id' => $referrer->id,
            'hired_user_id' => $hired->id,
            'rate' => $reward->rate,
        ]);

        return $reward;
    }

    public function update(HrReferralReward $reward, string $status, ?string $amount, ?string $note, User $actor): HrReferralReward
    {
        if (! $this->access->managesCompany($actor, $reward->application?->requisition?->company_id)) {
            throw new LeaveDenied('Only HR of the requisition\'s company updates its referral rewards.');
        }

        if (! array_key_exists($status, HrReferralReward::STATUSES)) {
            throw new LeaveDenied('Choose a status.');
        }

        if ($reward->referrer_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR updates a reward you are owed.');
        }

        $before = ['status' => $reward->status];
        $reward->update([
            'status' => $status,
            'amount' => ($amount ?? '') === '' ? null : number_format((float) $amount, 2, '.', ''),
            'note' => $note,
            'updated_by' => $actor->id,
        ]);
        $this->audit->record('hr_referral_reward_updated', $actor, 'hr_referral_reward', $reward->id, $before, ['status' => $status, 'amount_set' => $reward->amount !== null]);

        return $reward;
    }

    /** A warning when the hire left within the clawback period and the reward is not clawed back yet. */
    public function clawbackWarning(HrReferralReward $reward): ?string
    {
        $profile = $reward->hiredUser?->employeeProfile;

        if ($reward->status === 'clawed_back' || $profile?->left_on === null || $profile->joined_on === null) {
            return null;
        }

        $until = $profile->joined_on->addMonths($reward->clawback_months);

        return $profile->left_on->lessThan($until)
            ? 'Left on '.$profile->left_on->format('j M Y').', within '.$reward->clawback_months.' months of joining. Claw the reward back.'
            : null;
    }
}
