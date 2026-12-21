<?php

namespace App\Hr\Hiring;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeePay;
use App\Models\HrApplication;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrOffer;
use App\Models\User;
use App\Settings\SettingsStore;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;

/**
 * Job offers. HR prepares an offer from the requisition's grade and company and checks the pay against the salary
 * range. The check is made again when the offer is approved. An offer inside or below the range is approved by HR, the
 * preparer included; any other offer (above the maximum, with no grade, with no approved range, or with a range in
 * another currency) is approved by someone in HR other than the person who prepared it, or by an administrator. No
 * offer is prepared, approved or sent once the requisition is closed or its headcount is filled. The letter is drafted from the template of
 * the company's country and is issued only once every {placeholder} and [bracket] is filled in. HR records the
 * candidate's answer. HR here is HR of the offer's company (the requisition's, when the offer names none); the letter
 * templates are the whole group's and are kept by group HR. Preparing, approving, issuing and downloading an offer
 * shows its pay, so it also takes HR access that includes the pay of the offer's company.
 */
final class Offers
{
    public const SETTING_TEMPLATES = 'hr_offer_templates';

    public const DEFAULT_PROBATION_MONTHS = 6;

    /** The range results an offer's preparer may approve themselves: anything else needs a second person. */
    public const SELF_APPROVABLE = ['inside', 'below'];

    /** The words HR may use in a template, each replaced from the offer. */
    public const PLACEHOLDERS = ['name', 'designation', 'company', 'grade', 'start_date', 'currency', 'gross', 'basic', 'housing', 'transport', 'other', 'probation_months', 'notice'];

    /** The standard letter, about 4,000 words: see OfferLetterTemplate. */
    public const DEFAULT_TEMPLATE = OfferLetterTemplate::TEXT;

    /** The longest template or letter HR may write, in characters. */
    public const MAX_LETTER = 40000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SalaryCheck $salaryCheck,
        private readonly SettingsStore $settings,
        private readonly Pipeline $pipeline,
        private readonly Requisitions $requisitions,
        private readonly HiringAccess $hiring,
        private readonly PayAccess $payAccess,
    ) {}

    /** Refuses unless the person's HR access includes the pay of the offer's company. */
    public function assertSeesPay(User $actor, ?int $companyId): void
    {
        if (! $this->payAccess->coversCompany($actor, $companyId)) {
            throw new LeaveDenied('Offer amounts are kept by HR whose access includes pay. Ask them to prepare, approve or issue this offer.');
        }
    }

    /**
     * What a new offer starts from: the requisition's company, grade and title, the grade's notice period and the
     * company's currency.
     *
     * @return array{company_id: int|null, grade_id: int|null, designation: string, start_on: string, probation_months: int, notice_months: int, currency: string}
     */
    public function defaults(HrApplication $application): array
    {
        $requisition = $application->requisition;

        return [
            'company_id' => $requisition?->company_id,
            'grade_id' => $requisition?->grade_id,
            'designation' => (string) ($requisition?->title ?? ''),
            'start_on' => LeaveDesk::today()->addMonth()->toDateString(),
            'probation_months' => self::DEFAULT_PROBATION_MONTHS,
            'notice_months' => $requisition?->grade?->notice_months ?? 1,
            'currency' => $requisition?->company?->currency ?? 'USD',
        ];
    }

    /**
     * @param  array<string, mixed>  $input  company_id, grade_id, designation, start_on, probation_months, notice_months (optional) and the pay parts.
     */
    public function prepare(HrApplication $application, array $input, User $actor): HrOffer
    {
        $this->assertHr($actor);
        $requisition = $application->requisition()->firstOrFail();
        $this->hiring->authorizeRequisition($actor, $requisition);
        $input['company_id'] = empty($input['company_id']) ? $requisition->company_id : (int) $input['company_id'];

        if (! $this->access->managesCompany($actor, $input['company_id'])) {
            throw new LeaveDenied('You can make an offer only in a company you look after.');
        }

        $this->assertSeesPay($actor, $input['company_id']);

        if ($application->isFinal()) {
            throw new LeaveDenied('This application is already '.lcfirst($application->stageLabel()).'.');
        }

        if ($application->offers()->whereIn('status', [HrOffer::DRAFT, HrOffer::APPROVED, HrOffer::SENT])->exists()) {
            throw new LeaveDenied('This candidate already has an open offer. Withdraw it before preparing another.');
        }

        $this->requisitions->assertHasPlace($requisition);

        $company = empty($input['company_id']) ? null : HrCompany::query()->find($input['company_id']);
        $grade = empty($input['grade_id']) ? null : HrGrade::query()->find($input['grade_id']);
        $offer = new HrOffer([
            'application_id' => $application->id,
            'company_id' => $company?->id,
            'grade_id' => $grade?->id,
            'designation' => trim((string) $input['designation']),
            'start_on' => $input['start_on'],
            'probation_months' => (int) ($input['probation_months'] ?? self::DEFAULT_PROBATION_MONTHS),
            'notice_months' => isset($input['notice_months']) && $input['notice_months'] !== '' ? (int) $input['notice_months'] : ($grade?->notice_months ?? 1),
            'currency' => strtoupper((string) ($company?->currency ?: 'USD')),
            'status' => HrOffer::DRAFT,
            'prepared_by' => $actor->id,
        ]);

        foreach (array_keys(EmployeePay::PARTS) as $part) {
            $offer->{$part} = number_format((float) ($input[$part] ?? 0), 2, '.', '');
        }

        $offer->range_check = $this->salaryCheck->check($company, $grade, $offer->gross(), $offer->currency)['status'];

        DB::transaction(function () use ($offer, $application, $actor): void {
            $offer->save();

            if ($application->stage !== 'offer') {
                $this->pipeline->record($application, 'offer', null, $actor);
            }

            $this->audit->record('hr_offer_prepared', $actor, 'hr_offer', $offer->id, null, [
                'application_id' => $application->id,
                'grade_id' => $offer->grade_id,
                'range_check' => $offer->range_check,
            ]);
        });

        return $offer;
    }

    /** @return array{status: string, text: string, range: array{currency: string, min: float, mid: float, max: float}|null} */
    public function rangeCheck(HrOffer $offer): array
    {
        return $this->salaryCheck->check($offer->company, $offer->grade, $offer->gross(), $offer->currency);
    }

    /** Whether a range check result needs someone other than the preparer to approve the offer. */
    public static function needsSecondPerson(string $rangeStatus): bool
    {
        return ! in_array($rangeStatus, self::SELF_APPROVABLE, true);
    }

    /**
     * Whether this person may approve the offer: HR, and when the offer is not inside or below an approved range in
     * its own currency, never the person who prepared it. The range is checked as it stands now.
     */
    public function canApprove(User $actor, HrOffer $offer, ?string $rangeStatus = null): bool
    {
        $rangeStatus ??= $this->rangeCheck($offer)['status'];

        return $offer->status === HrOffer::DRAFT
            && $this->hiring->managesOffer($actor, $offer)
            && (! self::needsSecondPerson($rangeStatus) || $offer->prepared_by !== $actor->id);
    }

    public function approve(HrOffer $offer, User $actor): HrOffer
    {
        $this->assertHr($actor, $offer);
        $this->assertSeesPay($actor, $this->companyOf($offer));
        $this->assertStatus($offer, [HrOffer::DRAFT]);
        $this->assertRequisitionHasPlace($offer);

        $check = $this->rangeCheck($offer);

        if (! $this->canApprove($actor, $offer, $check['status'])) {
            throw new LeaveDenied(self::secondPersonReason($offer, $check).', so someone else in HR, or an administrator, approves it.');
        }

        $offer->update(['status' => HrOffer::APPROVED, 'range_check' => $check['status'], 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->audit->record('hr_offer_approved', $actor, 'hr_offer', $offer->id, null, ['range_check' => $offer->range_check]);

        return $offer;
    }

    /**
     * Why an offer needs a second person, in a few words.
     *
     * @param  array{status: string, text: string, range: array{currency: string, min: float, mid: float, max: float}|null}  $check
     */
    public static function secondPersonReason(HrOffer $offer, array $check): string
    {
        return match (true) {
            $check['status'] === 'above' => 'This offer is above the salary range',
            $offer->grade_id === null => 'This offer has no grade to check the salary range against',
            $check['range'] === null => 'There is no approved salary range for this offer\'s grade',
            default => 'The salary range is in '.$check['range']['currency'].', not '.$offer->currency.', so this offer could not be checked against it',
        };
    }

    /** The template for a country: its own, or the default one. */
    public function template(?string $country): string
    {
        $templates = $this->templates();
        $own = $country === null ? '' : trim((string) ($templates[strtoupper($country)] ?? ''));

        return $own !== '' ? $own : (trim((string) ($templates['default'] ?? '')) ?: OfferLetterTemplate::standard());
    }

    /** @return array<string, string> The default template and any country's own, by country code. */
    public function templates(): array
    {
        $saved = array_filter((array) $this->settings->get(self::SETTING_TEMPLATES, []), fn (mixed $text): bool => is_string($text) && trim($text) !== '');

        // A default saved before the full letter existed, and never changed, gives way to the full letter.
        if (trim((string) ($saved['default'] ?? '')) === trim(OfferLetterTemplate::SHORT)) {
            unset($saved['default']);
        }

        return ['default' => $saved['default'] ?? OfferLetterTemplate::standard()] + $saved;
    }

    /**
     * Saves the default template and each country's own; a country left blank uses the default.
     *
     * @param  array<string, string|null>  $templates  By "default" or a two-letter country code.
     */
    public function saveTemplates(array $templates, User $actor): void
    {
        if (! $this->access->managesGroup($actor)) {
            throw new LeaveDenied('Only HR for the whole group changes the offer letter templates.');
        }

        $clean = [];

        foreach ($templates as $key => $text) {
            $key = $key === 'default' ? 'default' : strtoupper((string) $key);

            if (($key === 'default' || preg_match('/^[A-Z]{2}$/', $key) === 1) && trim((string) $text) !== '') {
                $clean[$key] = mb_substr(trim((string) $text), 0, self::MAX_LETTER);
            }
        }

        $this->settings->set(self::SETTING_TEMPLATES, $clean, $actor);
        $this->audit->record('hr_offer_templates_saved', $actor, 'setting', null, null, ['templates' => array_keys($clean)]);
    }

    /** The letter text HR starts from: the country's template with the offer's details filled in. */
    public function draftLetter(HrOffer $offer): string
    {
        $money = fn (float|string|null $amount): string => number_format((float) $amount, 2);
        $name = $offer->application?->candidate?->name ?? '[candidate name]';
        $values = [
            'name' => $name,
            'designation' => $offer->designation,
            'company' => $offer->company?->name ?? app(Branding::class)->organisationName(),
            'grade' => $offer->grade?->name ?? '[grade]',
            'start_date' => $offer->start_on->format('j F Y'),
            'currency' => $offer->currency,
            'gross' => $money($offer->gross()),
            'basic' => $money($offer->basic),
            'housing' => $money($offer->housing),
            'transport' => $money($offer->transport),
            'other' => $money($offer->other),
            'probation_months' => (string) $offer->probation_months,
            'notice' => $offer->notice_months.' '.($offer->notice_months === 1 ? 'month' : 'months'),
        ];

        return strtr($this->template($offer->company?->country), array_combine(
            array_map(fn (string $key): string => '{'.$key.'}', array_keys($values)),
            array_values($values),
        ));
    }

    /** Issues the letter and marks the offer sent. Refused while any {placeholder} or [bracket] is left. */
    public function send(HrOffer $offer, string $body, User $actor): HrOffer
    {
        $this->assertHr($actor, $offer);
        $this->assertSeesPay($actor, $this->companyOf($offer));
        $this->assertStatus($offer, [HrOffer::APPROVED]);
        $this->assertRequisitionHasPlace($offer);

        if (preg_match('/\{[^}]*\}|\[[^\]]*\]/', $body) === 1) {
            throw new LeaveDenied('Fill in or remove the parts in {curly brackets} and [square brackets] before issuing the offer letter.');
        }

        $offer->update(['status' => HrOffer::SENT, 'letter_body' => trim($body), 'sent_at' => now()]);
        $this->audit->record('hr_offer_sent', $actor, 'hr_offer', $offer->id);

        return $offer;
    }

    /** HR records the candidate's answer to a sent offer. */
    public function answer(HrOffer $offer, bool $accepted, ?string $note, User $actor): HrOffer
    {
        $this->assertHr($actor, $offer);
        $this->assertStatus($offer, [HrOffer::SENT]);

        $offer->update(['status' => $accepted ? HrOffer::ACCEPTED : HrOffer::DECLINED, 'answered_at' => now(), 'answer_note' => $note]);
        $this->audit->record($accepted ? 'hr_offer_accepted' : 'hr_offer_declined', $actor, 'hr_offer', $offer->id, null, ['note' => $note]);

        return $offer;
    }

    public function withdraw(HrOffer $offer, ?string $note, User $actor): HrOffer
    {
        $this->assertHr($actor, $offer);
        $this->assertStatus($offer, [HrOffer::DRAFT, HrOffer::APPROVED, HrOffer::SENT]);

        $offer->update(['status' => HrOffer::WITHDRAWN, 'answered_at' => now(), 'answer_note' => $note]);
        $this->audit->record('hr_offer_withdrawn', $actor, 'hr_offer', $offer->id, null, ['note' => $note]);

        return $offer;
    }

    public function pdf(HrOffer $offer): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.hiring.offer-letter', [
            'offer' => $offer,
            'paragraphs' => preg_split('/\R{2,}/', (string) $offer->letter_body) ?: [],
            'address' => app(Branding::class)->organisationAddress(),
        ])->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** The company an offer is made in: its own, or the requisition's when it names none. */
    public function companyOf(HrOffer $offer): ?int
    {
        $companyId = $offer->company_id ?? $offer->application?->requisition?->company_id;

        return $companyId === null ? null : (int) $companyId;
    }

    /** @param  list<string>  $statuses */
    private function assertStatus(HrOffer $offer, array $statuses): void
    {
        if (! in_array($offer->status, $statuses, true)) {
            throw new LeaveDenied('This offer is '.lcfirst($offer->statusLabel()).'.');
        }
    }

    private function assertRequisitionHasPlace(HrOffer $offer): void
    {
        $this->requisitions->assertHasPlace($offer->application()->firstOrFail()->requisition()->firstOrFail());
    }

    private function assertHr(User $actor, ?HrOffer $offer = null): void
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR handles offers.');
        }

        if ($offer !== null) {
            $this->hiring->authorizeOffer($actor, $offer);
        }
    }
}
