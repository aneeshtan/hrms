<?php

namespace Database\Seeders\HrmsDemo;

use App\Models\HrApplication;
use App\Models\HrApplicationStage;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCompetency;
use App\Models\HrAppraisalCycle;
use App\Models\HrCalibrationStep;
use App\Models\HrCandidate;
use App\Models\HrGoal;
use App\Models\HrInterview;
use App\Models\HrInterviewEvaluation;
use App\Models\HrOffer;
use App\Models\HrPip;
use App\Models\HrRating;
use App\Models\HrRequisition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hiring and performance: open requisitions across the group with candidates in every stage, interviews and offers;
 * last year's review closed with ratings on a bell curve; this year's review in calibration, and four improvement
 * plans.
 */
final class TalentPart
{
    /** @var list<string> */
    public array $skipped = [];

    /** @var array<string, list<array{0: string, 1: string}>> Goals by department: title and measure. */
    private const GOALS = [
        'Sales' => [['Grow revenue from key accounts', '+12% against last year'], ['Win new customers', '15 new accounts'], ['Keep the pipeline healthy', '3x cover every quarter'], ['Improve forecast accuracy', 'Within 10% each month']],
        'Customer Service' => [['Answer customers faster', 'First reply within 2 hours'], ['Raise satisfaction', 'CSAT 4.5 or better'], ['Cut repeat complaints', '-20% on last year']],
        'Operations' => [['Deliver on time', '97% on-time'], ['Keep the site safe', 'Zero lost-time incidents'], ['Reduce stock differences', 'Below 0.5% at each count'], ['Lower operating cost', '-5% per unit']],
        'Engineering' => [['Ship the roadmap items', 'All Q1–Q4 milestones'], ['Improve quality', 'Fewer than 5 escaped defects a release'], ['Mentor a junior colleague', 'Monthly sessions'], ['Reduce incident time', 'Median under 1 hour']],
        'Finance' => [['Close the month faster', 'Day 5 close'], ['Clean audit', 'No material findings'], ['Collect on time', 'Overdue debt below 8%']],
        'Human Resources' => [['Fill roles faster', 'Under 45 days to hire'], ['Complete the reviews on time', '100% by the deadline'], ['Lift engagement', '+5 points in the pulse survey']],
        'IT' => [['Keep systems up', '99.9% availability'], ['Resolve tickets quickly', '90% within SLA'], ['Finish the security programme', 'All actions closed']],
        'Legal' => [['Turn contracts around', 'Within 5 working days'], ['Train the business', 'Two sessions a quarter']],
        'Marketing' => [['Generate qualified leads', '1,200 in the year'], ['Launch the new website', 'Live by Q3'], ['Grow brand awareness', '+15% followers']],
        'Procurement' => [['Save on spend', '4% on addressable spend'], ['Cut supplier lead times', '-10 days'], ['Onboard approved suppliers', 'All critical suppliers vetted']],
    ];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->hiring();
        $this->performance();
    }

    private function hiring(): void
    {
        $demo = $this->demo;
        $chief = $demo->personas['chief'];
        $roles = [
            ['Senior Account Executive', 'Sales', 'E', 'MGT'], ['Customer Service Executive', 'Customer Service', 'C', 'MGT'], ['Warehouse Supervisor', 'Operations', 'D', 'MGT-SHJ'],
            ['Site Engineer', 'Engineering', 'E', 'MES'], ['HSE Officer', 'Operations', 'D', 'MES-RUW'], ['Facilities Supervisor', 'Operations', 'D', 'MFM'],
            ['Key Account Manager', 'Sales', 'F', 'MSA'], ['Accountant', 'Finance', 'D', 'MSA'], ['Sales Executive', 'Sales', 'C', 'MSA-JED'],
            ['Store Manager', 'Sales', 'E', 'MRA'], ['Business Development Manager', 'Sales', 'F', 'MUK'], ['Software Engineer', 'Engineering', 'D', 'MUK'],
            ['Customer Success Specialist', 'Customer Service', 'D', 'MUK-MAN'], ['Senior Software Engineer', 'Engineering', 'E', 'MTI'], ['QA Engineer', 'Engineering', 'D', 'MTI'],
            ['Data Analyst', 'Engineering', 'D', 'MTI-PNQ'], ['Solutions Architect', 'Engineering', 'G', 'MDL'], ['IT Support Engineer', 'IT', 'C', 'MTI-MAA'],
            ['Regional Marketing Manager', 'Marketing', 'F', 'MAP'], ['Account Executive', 'Sales', 'D', 'MAP'], ['Project Engineer', 'Engineering', 'E', 'MDE'],
            ['Financial Analyst', 'Finance', 'E', 'HOLD'], ['Legal Counsel', 'Legal', 'G', 'HOLD'], ['HR Business Partner', 'Human Resources', 'F', 'MGT'],
            ['Buyer', 'Procurement', 'C', 'MDE-HAM'],
        ];
        $openCount = min(count($roles), $demo->scaled(25, 8));
        $candidateTarget = $demo->scaled(180, 30);
        $perRequisition = max(3, intdiv($candidateTarget, $openCount));

        foreach (array_slice($roles, 0, $openCount) as $index => [$title, $department, $grade, $code]) {
            $unit = $demo->codes[$code];
            $status = match (true) {
                $index % 11 === 5 => HrRequisition::WAITING,
                $index % 13 === 7 => HrRequisition::DRAFT,
                default => HrRequisition::APPROVED,
            };
            $this->requisition($title, $department, $grade, $unit, $status, $status === HrRequisition::APPROVED ? $perRequisition + $demo->rand(-2, 4) : 0, $chief);
        }

        foreach (array_slice($roles, 0, $demo->scaled(8, 2)) as [$title, $department, $grade, $code]) {
            $this->requisition($title, $department, $grade, $demo->codes[$code], HrRequisition::CLOSED, $demo->rand(3, 6), $chief);
        }
    }

    private function requisition(string $title, string $department, string $grade, int $unit, string $status, int $candidates, int $chief): void
    {
        $demo = $this->demo;
        $company = $demo->companies[$unit];
        $manager = $this->headOf($unit, $department);
        $hr = $demo->hrFor[$unit] ?? $demo->hrFor[$company['parent'] ?? $unit] ?? $chief;
        $opened = $status === HrRequisition::CLOSED ? $demo->today->subDays($demo->rand(120, 300)) : $demo->today->subDays($demo->rand(3, 70));
        $pay = OrgPart::payOf($demo, ['unit' => $unit, 'grade' => $grade]);
        $approved = in_array($status, [HrRequisition::APPROVED, HrRequisition::CLOSED], true);
        $id = $demo->insertGetId('hr_requisitions', $demo->row(HrRequisition::class, [
            'title' => $title, 'department_id' => $demo->departments[$department], 'company_id' => $unit, 'grade_id' => $demo->grades[$grade],
            'reason' => $demo->chance(0.55) ? 'new' : 'replacement', 'headcount' => $demo->chance(0.15) ? 2 : 1,
            'budget_monthly' => number_format($pay['basic'] + (float) $pay['housing'] + (float) $pay['transport'] + (float) $pay['other'], 2, '.', ''),
            'description' => 'We are looking for a '.strtolower($title).' to join the '.$department.' team in '.$company['city'].'.',
            'location' => $company['city'], 'employment_type' => 'employee', 'criteria' => HrRequisition::DEFAULT_CRITERIA,
            'requested_by' => $manager, 'hiring_manager_id' => $manager, 'manager_approver_id' => $demo->people[$manager]['manager'] ?? null,
            'status' => $status, 'approval_step' => $status === HrRequisition::WAITING ? HrRequisition::STEP_HR : null,
            'submitted_at' => $status === HrRequisition::DRAFT ? null : $demo->at($opened),
            'manager_approved_at' => $status === HrRequisition::DRAFT ? null : $demo->at($opened->addDay()),
            'decided_by' => $approved ? $hr : null, 'decided_at' => $approved ? $demo->at($opened->addDays(2)) : null,
            'closed_reason' => $status === HrRequisition::CLOSED ? 'filled' : null,
            'closed_at' => $status === HrRequisition::CLOSED ? $demo->at($opened->addDays($demo->rand(40, 90))) : null,
        ], $demo->at($opened)));

        for ($i = 0; $i < $candidates; $i++) {
            $this->candidate($id, $unit, $grade, $title, $opened, $status === HrRequisition::CLOSED ? ($i === 0 ? 'hired' : $demo->pick(['rejected', 'rejected', 'withdrawn'])) : null, $hr, $manager);
        }
    }

    private function headOf(int $unit, string $department): int
    {
        foreach ($this->demo->people as $person) {
            if ($person['active'] && $person['unit'] === $unit && $person['dept'] === $department && in_array($person['level'], ['head', 'exec', 'manager'], true)) {
                return $person['id'];
            }
        }

        foreach ($this->demo->people as $person) {
            if ($person['active'] && $person['unit'] === $unit && in_array($person['level'], ['gm', 'country', 'ceo'], true)) {
                return $person['id'];
            }
        }

        return $this->demo->personas['chief'];
    }

    private function candidate(int $requisitionId, int $unit, string $grade, string $title, CarbonImmutable $opened, ?string $stage, int $hr, int $manager): void
    {
        $demo = $this->demo;
        $country = $demo->companies[$unit]['country'];
        $gender = $demo->chance(0.45) ? 'female' : 'male';
        $nationality = (string) $demo->weighted(Names::MIX[$country]);
        ['first' => $first, 'last' => $last] = Names::draw($demo, $nationality, $gender);
        $source = (string) $demo->weighted(['job_board' => 45, 'referral' => 15, 'agency' => 15, 'direct' => 20, 'internal' => 5]);
        $referrer = $source === 'referral' ? $demo->pick(array_keys($demo->active())) : null;
        $applied = $opened->addDays($demo->rand(1, max(2, (int) $opened->diffInDays($demo->today) - 1)))->min($demo->today);
        $candidateId = $demo->insertGetId('hr_candidates', $demo->row(HrCandidate::class, [
            'name' => $first.' '.$last, 'email' => strtolower(Names::slug($first).'.'.Names::slug($last)).$demo->rand(1, 999).'@mail.example',
            'phone' => '+'.$demo->rand(30, 99).' '.$demo->rand(100, 999).' '.$demo->rand(1000000, 9999999), 'source' => $source,
            'referred_by' => $referrer, 'created_by' => $hr,
        ], $demo->at($applied)));
        $stage ??= (string) $demo->weighted(['new' => 26, 'screening' => 22, 'interview' => 22, 'offer' => 6, 'rejected' => 20, 'withdrawn' => 4]);
        $path = match ($stage) {
            'new' => ['new'],
            'screening' => ['new', 'screening'],
            'interview' => ['new', 'screening', 'interview'],
            'offer' => ['new', 'screening', 'interview', 'offer'],
            'hired' => ['new', 'screening', 'interview', 'offer', 'hired'],
            default => [...array_slice(['new', 'screening', 'interview'], 0, $demo->rand(1, 3)), $stage],
        };
        $day = $applied;
        $stages = [];

        foreach ($path as $index => $step) {
            if ($index > 0) {
                $day = $day->addDays($demo->rand(2, 9))->min($demo->today);
            }

            $stages[] = [$index === 0 ? null : $path[$index - 1], $step, $day];
        }

        $applicationId = $demo->insertGetId('hr_applications', $demo->row(HrApplication::class, [
            'candidate_id' => $candidateId, 'requisition_id' => $requisitionId, 'stage' => $stage, 'stage_changed_at' => $demo->at($day), 'created_by' => $hr,
        ], $demo->at($applied)));
        $rows = [];

        foreach ($stages as [$from, $to, $on]) {
            $rows[] = $demo->row(HrApplicationStage::class, [
                'application_id' => $applicationId, 'from_stage' => $from, 'to_stage' => $to,
                'note' => $to === 'rejected' ? $demo->pick(['Not enough experience for the grade.', 'Salary expectations well above the budget.', 'Another candidate was a closer fit.']) : null,
                'changed_by' => $hr,
            ], $demo->at($on));
        }

        $demo->insert('hr_application_stages', $rows);

        if (in_array('interview', $path, true)) {
            $when = $stages[2][2]->addDays($demo->rand(1, 5));
            $upcoming = $stage === 'interview' && $demo->chance(0.5);
            $when = $upcoming ? $demo->today->addDays($demo->rand(1, 8)) : $when->min($demo->today->subDay());
            $interviewId = $demo->insertGetId('hr_interviews', $demo->row(HrInterview::class, [
                'application_id' => $applicationId, 'scheduled_at' => $demo->at($when, $demo->rand(9, 16)), 'mode' => $demo->pick(array_keys(HrInterview::MODES)),
                'location' => $demo->companies[$unit]['city'].' office', 'created_by' => $hr,
            ], $demo->at($stages[2][2])));

            if (! $upcoming) {
                $good = in_array($stage, ['offer', 'hired'], true);
                $demo->insert('hr_interview_evaluations', [$demo->row(HrInterviewEvaluation::class, [
                    'interview_id' => $interviewId, 'user_id' => $manager,
                    'ratings' => array_map(fn (): int => $good ? $demo->rand(4, 5) : $demo->rand(2, 4), HrRequisition::DEFAULT_CRITERIA),
                    'recommendation' => $good ? 'hire' : $demo->pick(['maybe', 'no', 'hire']), 'comments' => $good ? 'Strong on the role skills and a clear communicator.' : 'Solid, though lighter on experience than we need.',
                    'submitted_at' => $demo->at($when, 17),
                ], $demo->at($when, 17))]);
            }
        }

        if (in_array($stage, ['offer', 'hired'], true)) {
            $pay = OrgPart::payOf($demo, ['unit' => $unit, 'grade' => $grade]);
            $offerStatus = $stage === 'hired' ? HrOffer::ACCEPTED : $demo->pick([HrOffer::DRAFT, HrOffer::APPROVED, HrOffer::SENT]);
            $sent = in_array($offerStatus, [HrOffer::SENT, HrOffer::ACCEPTED], true);
            $money = fn (?float $amount): ?string => $amount === null ? null : number_format($amount, 2, '.', '');
            $demo->insert('hr_offers', [$demo->row(HrOffer::class, [
                'application_id' => $applicationId, 'company_id' => $unit, 'grade_id' => $demo->grades[$grade], 'designation' => $title,
                'start_on' => $day->addDays(30)->toDateString(), 'probation_months' => 6, 'notice_months' => 1, 'currency' => $pay['currency'],
                'basic' => $money($pay['basic']), 'housing' => $money($pay['housing']), 'transport' => $money($pay['transport']), 'other' => $money($pay['other']),
                'range_check' => 'inside', 'status' => $offerStatus, 'prepared_by' => $hr,
                'approved_by' => $offerStatus === HrOffer::DRAFT ? null : $demo->personas['chief'],
                'approved_at' => $offerStatus === HrOffer::DRAFT ? null : $demo->at($day),
                'sent_at' => $sent ? $demo->at($day, 15) : null, 'answered_at' => $offerStatus === HrOffer::ACCEPTED ? $demo->at($day->addDays(2)->min($demo->today)) : null,
            ], $demo->at($day))]);
        }
    }

    private function performance(): void
    {
        $demo = $this->demo;
        $chief = $demo->personas['chief'];
        $year = $demo->today->year;
        $last = $year - 1;
        $closedId = $demo->insertGetId('hr_appraisal_cycles', $demo->row(HrAppraisalCycle::class, [
            'year' => $last, 'name' => 'Performance review '.$last, 'status' => HrAppraisalCycle::CLOSED,
            'goal_setting_from' => "{$last}-01-15", 'goal_setting_to' => "{$last}-02-28", 'mid_year_from' => "{$last}-06-15", 'mid_year_to' => "{$last}-07-15",
            'self_due_on' => "{$last}-11-30", 'manager_due_on' => "{$last}-12-15", 'calibration_due_on' => ($last + 1).'-01-20', 'cut_off_on' => "{$last}-10-01",
            'goal_weight' => 70, 'competency_weight' => 30, 'competencies' => HrAppraisalCycle::DEFAULT_COMPETENCIES, 'created_by' => $chief,
            'closed_at' => $demo->at(CarbonImmutable::create($year, 1, 28)),
        ], $demo->at(CarbonImmutable::create($last, 1, 10))));
        $openId = $demo->insertGetId('hr_appraisal_cycles', $demo->row(HrAppraisalCycle::class, [
            'year' => $year, 'name' => 'Performance review '.$year, 'status' => HrAppraisalCycle::CALIBRATION,
            'goal_setting_from' => "{$year}-01-15", 'goal_setting_to' => "{$year}-02-28", 'mid_year_from' => "{$year}-06-15", 'mid_year_to' => "{$year}-07-15",
            'self_due_on' => $demo->today->subDays(25)->toDateString(), 'manager_due_on' => $demo->today->subDays(8)->toDateString(),
            'calibration_due_on' => $demo->today->addDays(20)->toDateString(), 'cut_off_on' => "{$year}-10-01",
            'goal_weight' => 70, 'competency_weight' => 30, 'competencies' => HrAppraisalCycle::DEFAULT_COMPETENCIES, 'created_by' => $chief,
        ], $demo->at(CarbonImmutable::create($year, 1, 8))));

        $lastRatings = $this->cycle($closedId, CarbonImmutable::create($last, 10, 1), true);
        $this->cycle($openId, CarbonImmutable::create($year, 10, 1), false);
        $this->pips($lastRatings, $year);
    }

    /**
     * Appraisals, goals and competencies for everyone who joined before the cut-off. A closed cycle has final ratings
     * and writes them to the rating history; the open one is part-way through calibration.
     *
     * @return array<int, array{appraisal: int, rating: float}>
     */
    private function cycle(int $cycleId, CarbonImmutable $cutOff, bool $closed): array
    {
        $demo = $this->demo;
        $people = array_filter($demo->people, fn (array $person): bool => $person['joined']->lessThan($cutOff) && $person['level'] !== 'ceo' && $person['type'] !== 'consultant'
            && ($closed ? ($person['left'] === null || $person['left']->greaterThan($cutOff->addMonths(4))) : $person['active']));
        $chief = $demo->personas['chief'];
        $year = $cutOff->year;
        $rows = [];
        $meta = [];

        foreach ($people as $person) {
            $rating = $demo->bell(3.2, 0.65);
            $manager = $person['manager'];
            $level = $closed ? 'done' : ($manager === $demo->personas['manager'] ? 'rm' : (string) $demo->weighted(['rm' => 15, 'second' => 20, 'hod' => 20, 'hr' => 15, 'done' => 30]));
            $submitted = $closed || $demo->chance(0.94);
            $calibrated = $level === 'rm' || ! $submitted ? null : max(1.0, min(5.0, round($rating + ($demo->chance(0.25) ? $demo->pick([-0.5, 0.5]) : 0), 1)));
            $rows[] = $demo->row(HrAppraisal::class, [
                'cycle_id' => $cycleId, 'user_id' => $person['id'], 'goals_status' => HrAppraisal::GOALS_APPROVED,
                'goals_approved_at' => $demo->at(CarbonImmutable::create($year, 2, $demo->rand(10, 28))),
                'self_submitted_at' => $submitted ? $demo->at(CarbonImmutable::create($year, 11, $demo->rand(10, 28))->min($demo->today->subDays(10))) : null,
                'manager_submitted_at' => $submitted ? $demo->at(CarbonImmutable::create($year, 12, 1)->min($demo->today->subDays(9))->addDays($demo->rand(0, 6))) : null,
                'manager_rated_by' => $submitted ? $manager : null, 'overall_rating' => $submitted ? $rating : null,
                'calibrated_rating' => $calibrated, 'calibration_level' => $submitted ? $level : null,
                'potential' => $submitted ? (string) $demo->weighted(['low' => 20, 'medium' => 60, 'high' => 20]) : null,
                'hr_confirmed_at' => $closed || $level === 'done' ? $demo->at($closed ? CarbonImmutable::create($year + 1, 1, 20) : $demo->today->subDays(2)) : null,
                'hr_confirmed_by' => $closed || $level === 'done' ? $chief : null,
                'final_rating' => $closed ? $calibrated : null,
            ], $demo->at(CarbonImmutable::create($year, 1, 20)));
            $meta[] = [$person, $calibrated ?? $rating, $level, $submitted];
        }

        $demo->insert('hr_appraisals', $rows);
        $ids = DB::table('hr_appraisals')->where('cycle_id', $cycleId)->pluck('id', 'user_id')->all();
        $goals = [];
        $competencies = [];
        $steps = [];
        $ratings = [];
        $result = [];

        foreach ($meta as [$person, $rating, $level, $submitted]) {
            $appraisalId = $ids[$person['id']];
            $pool = self::GOALS[$person['dept']];
            $picked = array_slice($pool, 0, min(count($pool), 3));
            $weights = count($picked) === 3 ? [40, 30, 30] : [60, 40];

            foreach ($picked as $index => [$title, $measure]) {
                $self = $submitted ? max(1.0, min(5.0, round($rating + $demo->pick([0, 0, 0.5, 1]), 0))) : null;
                $goals[] = $demo->row(HrGoal::class, [
                    'appraisal_id' => $appraisalId, 'title' => $title, 'measure' => $measure, 'weight' => $weights[$index] ?? 30,
                    'due_on' => $year.'-12-31', 'self_rating' => $self, 'manager_rating' => $submitted ? max(1.0, min(5.0, round($rating + $demo->pick([-0.5, 0, 0, 0.5]), 0))) : null,
                    'self_comment' => $submitted ? 'Delivered most of this; see the monthly reports.' : null,
                    'manager_comment' => $submitted ? $demo->pick(['Met the target.', 'Good progress, a little short of target.', 'Exceeded what we agreed.', 'Needs more focus next year.']) : null,
                ], $demo->at(CarbonImmutable::create($year, 2, 1)));
            }

            foreach (HrAppraisalCycle::DEFAULT_COMPETENCIES as $name) {
                $competencies[] = $demo->row(HrAppraisalCompetency::class, [
                    'appraisal_id' => $appraisalId, 'name' => $name,
                    'self_rating' => $submitted ? (float) $demo->rand(3, 5) : null, 'manager_rating' => $submitted ? max(1.0, min(5.0, round($rating + $demo->pick([-1, 0, 0, 1]), 0))) : null,
                ], $demo->at(CarbonImmutable::create($year, 2, 1)));
            }

            if ($submitted && $level !== 'rm') {
                $passed = $closed || $level === 'done' ? ['rm', 'second', 'hod', 'hr'] : array_slice(['rm', 'second', 'hod', 'hr'], 0, (int) array_search($level, ['rm', 'second', 'hod', 'hr'], true));
                $actors = [$person['manager'], $this->above($person['manager'], 1), $this->above($person['manager'], 2), $demo->personas['chief']];

                foreach ($passed as $index => $step) {
                    $steps[] = $demo->row(HrCalibrationStep::class, [
                        'appraisal_id' => $appraisalId, 'level' => $step, 'actor_id' => $actors[$index] ?? $demo->personas['chief'],
                        'rating_before' => $rating, 'rating_after' => $rating, 'potential' => null,
                        'reason' => null,
                    ], $demo->at($closed ? CarbonImmutable::create($year + 1, 1, 5 + $index * 3) : $demo->today->subDays(7 - $index)));
                }
            }

            if ($closed) {
                $ratings[] = $demo->row(HrRating::class, ['user_id' => $person['id'], 'year' => $year, 'rating' => $rating, 'source' => HrRating::APPRAISAL, 'appraisal_id' => $appraisalId], $demo->at(CarbonImmutable::create($year + 1, 1, 28)));
                $result[$person['id']] = ['appraisal' => $appraisalId, 'rating' => $rating];
            }
        }

        $demo->insert('hr_goals', $goals);
        $demo->insert('hr_appraisal_competencies', $competencies);
        $demo->insert('hr_calibration_steps', $steps);
        $demo->insert('hr_ratings', $ratings);

        return $result;
    }

    private function above(?int $userId, int $levels): ?int
    {
        for ($i = 0; $i < $levels && $userId !== null; $i++) {
            $userId = $this->demo->people[$userId]['manager'] ?? null;
        }

        return $userId;
    }

    /**
     * Four improvement plans for people rated low last year who are still here.
     *
     * @param  array<int, array{appraisal: int, rating: float}>  $ratings
     */
    private function pips(array $ratings, int $year): void
    {
        $demo = $this->demo;
        asort($ratings);
        uasort($ratings, fn (array $a, array $b): int => $a['rating'] <=> $b['rating']);
        $rows = [];
        $outcomes = ['open', 'open', 'extended', 'completed'];

        foreach (array_slice(array_filter($ratings, fn (array $rating, int $userId): bool => $demo->people[$userId]['active'] && $demo->people[$userId]['persona'] === null, ARRAY_FILTER_USE_BOTH), 0, 4, true) as $userId => $rating) {
            $outcome = array_shift($outcomes) ?? 'open';
            $start = $demo->today->subDays($outcome === 'completed' ? 150 : $demo->rand(20, 70));
            $rows[] = $demo->row(HrPip::class, [
                'appraisal_id' => $rating['appraisal'], 'user_id' => $userId,
                'objectives' => "Meet the monthly targets agreed with the manager.\nCome to every weekly check-in prepared.\nComplete the refresher course on Learning.",
                'support' => 'Weekly one-to-one with the manager, a buddy from the team and a training budget.',
                'review_dates' => [$start->addDays(30)->toDateString(), $start->addDays(60)->toDateString(), $start->addDays(90)->toDateString()],
                'outcome' => $outcome, 'outcome_note' => $outcome === 'completed' ? 'All objectives met; plan closed.' : ($outcome === 'extended' ? 'Good progress; extended by 30 days.' : null),
                'created_by' => $demo->hrFor[$demo->people[$userId]['company']] ?? $demo->personas['chief'],
            ], $demo->at($start));
        }

        $demo->insert('hr_pips', $rows);
    }
}
