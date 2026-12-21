<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Payroll\PayAccess;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompReview;
use App\Models\HrCompReviewLine;
use App\Models\HrGrade;
use App\Models\HrRewardLetter;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Increment, promotion and bonus letters. Once a review is finalised or a bonus approved, one person in HR drafts the
 * letters from the template of each person's country (or the default one), filling in the {placeholders}, and may
 * edit any of them. Someone else issues them; a letter is refused while any {placeholder} or [bracket] is left. The
 * person then downloads their own letter from their staff file.
 */
final class RewardLetters
{
    public const SETTING = 'hr_reward_letter_templates';

    public const DEFAULT_COUNTRY = 'default';

    public const PLACEHOLDERS = ['name', 'old_gross', 'new_gross', 'increase_pct', 'effective_on', 'bonus', 'currency', 'grade', 'designation'];

    public const PARTS = ['increment' => 'Increment letter', 'promotion' => 'Promotion letter', 'bonus' => 'Bonus letter', 'discretionary' => 'Closing paragraph (discretionary wording)'];

    public const DEFAULT_TEMPLATES = [
        'increment' => "Dear {name},\n\nFollowing this year's compensation review, we are pleased to tell you that your monthly gross pay rises by {increase_pct}% from {currency} {old_gross} to {currency} {new_gross}, from {effective_on}.\n\nYou remain {designation} on grade {grade}.",
        'promotion' => "Dear {name},\n\nWe are pleased to confirm your promotion to {designation} on grade {grade}, from {effective_on}.\n\nWith it your monthly gross pay rises by {increase_pct}% from {currency} {old_gross} to {currency} {new_gross}.",
        'bonus' => "Dear {name},\n\nIn recognition of your contribution this year, you will receive a bonus of {currency} {bonus}, paid on {effective_on}.",
        'discretionary' => 'Increases and bonuses are given at the discretion of the company. They depend on the results of the company and on your own, and do not create a right to any increase or bonus in future years. Please keep the contents of this letter confidential.',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SettingsStore $settings,
        private readonly SecondPerson $second,
        private readonly PayAccess $payAccess,
    ) {}

    /**
     * Every template set by country code, the default first.
     *
     * @return array<string, array<string, string>>
     */
    public function templates(): array
    {
        $templates = [self::DEFAULT_COUNTRY => self::DEFAULT_TEMPLATES];

        foreach ((array) $this->settings->get(self::SETTING, []) as $country => $set) {
            $templates[(string) $country] = array_merge(self::DEFAULT_TEMPLATES, array_filter(array_intersect_key(array_map('strval', (array) $set), self::DEFAULT_TEMPLATES), fn (string $text): bool => trim($text) !== ''));
        }

        return $templates;
    }

    /**
     * Saves the templates of one country, or of the default. A part left empty falls back to the default wording.
     *
     * @param  array<string, string|null>  $parts
     */
    public function saveTemplates(string $country, array $parts, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $country = $country === self::DEFAULT_COUNTRY ? $country : strtoupper($country);
        $this->payAccess->authorizeCountry($actor, $country === self::DEFAULT_COUNTRY ? null : $country);
        $all = (array) $this->settings->get(self::SETTING, []);
        $all[$country] = array_map(fn (?string $text): string => trim((string) $text), array_intersect_key($parts, self::DEFAULT_TEMPLATES));
        $this->settings->set(self::SETTING, $all, $actor);
    }

    /**
     * Drafts a letter for everyone in a finalised review with an increase or promotion, or in an approved bonus run
     * with a bonus, who has none yet.
     */
    public function prepare(HrCompReview|HrBonusRun $source, User $actor): int
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $companyId = $source->company_id === null ? null : (int) $source->company_id;
        $this->payAccess->authorizeRunFor($actor, $companyId);
        $this->assertFinal($source);

        $templates = $this->templates();
        $made = 0;

        DB::transaction(function () use ($source, $actor, $templates, &$made): void {
            $column = $source instanceof HrCompReview ? 'comp_review_id' : 'bonus_run_id';
            $existing = HrRewardLetter::query()->where($column, $source->id)->pluck('user_id')->flip();
            $lines = $source->lines()->with(['user.employeeProfile.company', 'user.employeeProfile.grade'])->get();

            foreach ($lines as $line) {
                if (isset($existing[$line->user_id]) || ! $this->deserves($line)) {
                    continue;
                }

                $kind = $line instanceof HrCompReviewLine ? ($line->promoted ? 'promotion' : 'increment') : 'bonus';
                $country = $line->user?->employeeProfile?->company?->country;
                $set = $templates[$country] ?? $templates[self::DEFAULT_COUNTRY];
                HrRewardLetter::query()->create([
                    'user_id' => $line->user_id,
                    'kind' => $kind,
                    $column => $source->id,
                    'body' => $this->fill($set[$kind]."\n\n".$set['discretionary'], $this->values($line, $source)),
                    'status' => HrRewardLetter::DRAFT,
                    'prepared_by' => $actor->id,
                ]);
                $made++;
            }
        });

        $this->audit->record('hr_reward_letters_prepared', $actor, $source instanceof HrCompReview ? 'hr_comp_review' : 'hr_bonus_run', $source->id, null, ['letters' => $made]);

        if ($made > 0) {
            $this->second->ask($actor, $made.' reward '.($made === 1 ? 'letter is' : 'letters are').' waiting to be issued', route('hr.rewards.letters.index'), $companyId, group: $companyId === null);
        }

        return $made;
    }

    /** Replaces each {placeholder} it has a value for; any other is left for HR to see. */
    public function fill(string $template, array $values): string
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', fn (array $match): string => array_key_exists($match[1], $values) && $values[$match[1]] !== null && $values[$match[1]] !== '' ? (string) $values[$match[1]] : $match[0], $template) ?? $template;
    }

    public function edit(HrRewardLetter $letter, string $body, User $actor): HrRewardLetter
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizePerson($actor, $letter->user()->firstOrFail());

        if ($letter->isIssued()) {
            throw new LeaveDenied('This letter is issued, so it no longer changes.');
        }

        if ($letter->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, handles your own letter.');
        }

        $letter->update(['body' => trim($body), 'prepared_by' => $actor->id]);
        $this->audit->record('hr_reward_letter_edited', $actor, 'hr_reward_letter', $letter->id, null, ['user_id' => $letter->user_id, 'kind' => $letter->kind]);

        return $letter;
    }

    public function issue(HrRewardLetter $letter, User $actor): HrRewardLetter
    {
        $person = $letter->user()->firstOrFail();
        $this->payAccess->authorizePerson($actor, $person);
        $this->second->assertMayApprove($letter->prepared_by, $actor, 'this letter', $person);

        if ($letter->isIssued()) {
            throw new LeaveDenied('This letter is already issued.');
        }

        if ($letter->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, issues your own letter.');
        }

        $this->assertFinal($letter->comp_review_id !== null ? $letter->review()->firstOrFail() : $letter->bonusRun()->firstOrFail());

        if (preg_match('/\{[^}]*\}|\[[^\]]*\]/', (string) $letter->body) === 1) {
            throw new LeaveDenied('Fill in or remove the parts in {curly} or [square] brackets before issuing '.$letter->user?->name.'\'s letter.');
        }

        $issuedAt = now();
        $letter->update([
            'status' => HrRewardLetter::ISSUED,
            'reference' => 'RW-'.$issuedAt->format('Y').'-'.str_pad((string) $letter->id, 5, '0', STR_PAD_LEFT),
            'issued_by' => $actor->id,
            'issued_at' => $issuedAt,
        ]);

        $this->audit->record('hr_reward_letter_issued', $actor, 'hr_reward_letter', $letter->id, null, ['user_id' => $letter->user_id, 'kind' => $letter->kind, 'reference' => $letter->reference]);
        $letter->user?->notify(new HrNotice(HrNotice::REWARD_LETTER_ISSUED, 'Your '.lcfirst($letter->kindLabel()).' is ready', 'Download it from My file. Reference '.$letter->reference.'.', route('hr.people.file', $letter->user_id).'#reward-letters'));

        return $letter;
    }

    /**
     * Issues every draft the actor may issue. Those with something left to fill in are reported, not issued.
     *
     * @return array{issued: int, refused: list<string>}
     */
    public function issueAll(User $actor): array
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $result = ['issued' => 0, 'refused' => []];

        $drafts = $this->payAccess->scope($actor)->constrainByUser(HrRewardLetter::query())->where('status', HrRewardLetter::DRAFT)->with('user:id,name')->orderBy('id');

        foreach ($drafts->get() as $letter) {
            if ($letter->prepared_by === $actor->id || $letter->user_id === $actor->id) {
                continue;
            }

            try {
                $this->issue($letter, $actor);
                $result['issued']++;
            } catch (LeaveDenied $refused) {
                $result['refused'][] = $refused->getMessage();
            }
        }

        return $result;
    }

    /** The person downloads their own issued letter; HR downloads the issued letters of people whose pay they see. */
    public function canDownload(User $actor, HrRewardLetter $letter): bool
    {
        return $letter->isIssued() && ($letter->user_id === $actor->id || ($letter->user !== null && $this->payAccess->coversPerson($actor, $letter->user)));
    }

    /**
     * A person's issued letters, newest first.
     *
     * @return Collection<int, HrRewardLetter>
     */
    public function issuedTo(User $person): Collection
    {
        return HrRewardLetter::query()->where('user_id', $person->id)->where('status', HrRewardLetter::ISSUED)->orderByDesc('issued_at')->get(['id', 'user_id', 'kind', 'reference', 'issued_at', 'status']);
    }

    public function pdf(HrRewardLetter $letter): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.rewards.letter-pdf', [
            'letter' => $letter,
            'paragraphs' => preg_split('/\R{2,}/', (string) $letter->body) ?: [],
            'address' => app(Branding::class)->organisationAddress(),
        ])->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * The values of a line's placeholders.
     *
     * @return array<string, string|null>
     */
    private function values(HrCompReviewLine|HrBonusLine $line, HrCompReview|HrBonusRun $source): array
    {
        $profile = $line->user?->employeeProfile;
        $grade = $line instanceof HrCompReviewLine && $line->promoted && $line->new_grade_id !== null ? HrGrade::query()->find($line->new_grade_id) : $profile?->grade;
        $values = [
            'name' => $line->user?->name,
            'currency' => $line->currency,
            'grade' => $grade === null ? null : $grade->code.($grade->name !== '' ? ' ('.$grade->name.')' : ''),
            'designation' => $profile?->designation,
        ];

        if ($line instanceof HrCompReviewLine) {
            return $values + [
                'old_gross' => number_format($line->gross(), 2),
                'new_gross' => number_format($line->gross('new'), 2),
                'increase_pct' => rtrim(rtrim(number_format($line->totalPct(), 2), '0'), '.'),
                'effective_on' => $source->effective_on->format('j F Y'),
            ];
        }

        return $values + ['bonus' => number_format((float) $line->amount, 2), 'effective_on' => $source->pay_on->format('j F Y')];
    }

    private function deserves(HrCompReviewLine|HrBonusLine $line): bool
    {
        return $line instanceof HrCompReviewLine ? ((float) $line->increase_amount > 0 || $line->promoted) : ($line->eligible && (float) $line->amount > 0);
    }

    private function assertFinal(HrCompReview|HrBonusRun $source): void
    {
        $final = $source instanceof HrCompReview ? $source->isFinalised() : $source->isApproved();

        if (! $final) {
            throw new LeaveDenied($source instanceof HrCompReview ? 'Letters are issued once the review is finalised.' : 'Letters are issued once the bonus is approved.');
        }
    }
}
