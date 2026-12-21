<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Engage\Surveys;
use App\Models\HrAnnouncement;
use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\HrCourseStep;
use App\Models\HrCourseStepProgress;
use App\Models\HrPolicy;
use App\Models\HrPolicySignature;
use App\Models\HrPolicyVersion;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\HrSuggestion;
use App\Models\HrSurvey;
use App\Models\HrSurveyAnswer;
use App\Models\HrSurveyInvitation;
use App\Models\HrSurveyQuestion;
use App\Models\HrSurveyResponse;
use App\Models\HrThanks;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The everyday side of HR: courses and who has done them, signed policies, three months of requests to the HR and IT
 * desks, surveys, thank-yous, suggestions, announcements and an award round. Last, a handful of unread notices for each
 * persona, sent once the real notification channel is back.
 */
final class CulturePart
{
    /** @var list<string> */
    public array $skipped = [];

    /** @var list<array{0: string, 1: string, 2: int, 3: bool, 4: bool, 5: list<array{0: string, 1: string}>}> Title, summary, minutes, mandatory, first week, steps (kind, title). */
    private const COURSES = [
        ['Information security essentials', 'Passwords, phishing and keeping customer data safe.', 25, true, false, [['text', 'Why it matters'], ['video', 'Spotting a phishing email'], ['text', 'Passwords and two-step sign-in'], ['text', 'Reporting an incident']]],
        ['Code of conduct and anti-bribery', 'How we do business, gifts and hospitality, and raising concerns.', 30, true, false, [['text', 'Our code in brief'], ['text', 'Gifts and hospitality'], ['video', 'Case studies'], ['text', 'Speaking up']]],
        ['Welcome to Meridian', 'Who we are, how the group fits together and your first week.', 20, false, true, [['text', 'Our story'], ['video', 'A message from the Chief Executive'], ['text', 'How the group is organised'], ['text', 'Your first week']]],
        ['Workplace health and safety', 'Staying safe at the office, the warehouse and on site.', 35, false, false, [['text', 'Hazards around you'], ['video', 'Manual handling'], ['text', 'Fire and first aid']]],
        ['Managing people well', 'One-to-ones, feedback and setting goals that matter.', 60, false, false, [['text', 'Your role as a manager'], ['video', 'Giving feedback'], ['text', 'Setting good goals'], ['text', 'Handling difficult conversations']]],
        ['Customer service excellence', 'Turning a complaint into a loyal customer.', 40, false, false, [['text', 'What customers expect'], ['video', 'Calls that go well'], ['text', 'Following up']]],
        ['Data protection in practice', 'Personal data, retention and requests from people about their data.', 30, false, false, [['text', 'What counts as personal data'], ['text', 'Keeping and deleting data'], ['text', 'Handling a request']]],
        ['Presenting with confidence', 'Plan, structure and deliver a clear presentation.', 45, false, false, [['video', 'Structure in three parts'], ['text', 'Slides that help'], ['text', 'Taking questions']]],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: float}> Title, summary, category and share signed. */
    private const POLICIES = [
        ['Employee handbook', 'Working hours, leave, conduct and benefits in one place.', 'handbook', 0.96],
        ['Information security policy', 'How we protect systems and data.', 'policy', 0.9],
        ['Anti-bribery and corruption policy', 'Gifts, hospitality and dealing with officials.', 'policy', 0.86],
        ['Remote and hybrid working policy', 'Who can work from home, and how.', 'policy', 0.78],
        ['Travel and expenses policy', 'Booking trips, per diems and claiming expenses.', 'policy', 0.71],
        ['Social media policy', 'Talking about work online.', 'policy', 0.62],
    ];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->courses();
        $this->policies();
        $this->helpdesk();
        $this->surveys();
        $this->recognition();
    }

    private function courses(): void
    {
        $demo = $this->demo;
        $chief = $demo->personas['chief'];
        $people = $demo->active();
        $created = $demo->today->subMonths(10);
        $enrolments = [];
        $progressPlan = [];

        foreach (self::COURSES as $index => [$title, $summary, $minutes, $mandatory, $dayOne, $steps]) {
            $courseId = $demo->insertGetId('hr_courses', $demo->row(HrCourse::class, [
                'title' => $title, 'summary' => $summary, 'estimated_minutes' => $minutes, 'mandatory' => $mandatory, 'day_one' => $dayOne,
                'any_order' => ! $mandatory, 'status' => HrCourse::PUBLISHED, 'renew_months' => $mandatory ? 12 : null,
                'department_id' => $title === 'Customer service excellence' ? $demo->departments['Customer Service'] : null, 'created_by' => $chief,
            ], $demo->at($created->addDays($index * 9))));
            $stepIds = [];

            foreach ($steps as $position => [$kind, $stepTitle]) {
                $stepIds[] = $demo->insertGetId('hr_course_steps', $demo->row(HrCourseStep::class, [
                    'hr_course_id' => $courseId, 'position' => $position + 1, 'kind' => $kind, 'title' => $stepTitle,
                    'body' => $kind === 'text' ? $summary."\n\nRead this page, then mark it done to move on." : null,
                    'video_url' => $kind === 'video' ? 'https://videos.meridian.example/learning/'.($index + 1).'-'.($position + 1) : null,
                ], $demo->at($created->addDays($index * 9))));
            }

            $audience = match (true) {
                $mandatory => $people,
                $dayOne => array_filter($people, fn (array $person): bool => $person['joined']->greaterThan($demo->today->subMonths(9))),
                $title === 'Managing people well' => array_filter($people, fn (array $person): bool => in_array($person['level'], ['manager', 'head'], true)),
                $title === 'Customer service excellence' => array_filter($people, fn (array $person): bool => $person['dept'] === 'Customer Service' && $demo->chance(0.7)),
                default => array_filter($people, fn (array $person): bool => $demo->chance(0.08)),
            };
            $assigned = $mandatory ? $demo->today->subDays($index === 0 ? 75 : 40) : null;

            foreach ($audience as $person) {
                $on = ($assigned ?? ($dayOne ? $person['joined'] : $demo->today->subDays($demo->rand(5, 200))))->max($person['joined']);
                $due = $mandatory ? $on->addDays(30) : ($dayOne ? $on->addDays(7) : null);
                $roll = $demo->rand(1, 100);
                $done = $mandatory ? $roll <= ($index === 0 ? 82 : 68) : ($dayOne ? $roll <= 85 : $roll <= 50);
                $started = $done || $roll <= ($mandatory ? 88 : 75);
                $stepsDone = $done ? count($stepIds) : ($started ? $demo->rand(1, count($stepIds) - 1) : 0);
                $finished = $done ? $on->addDays($demo->rand(1, 25))->min($demo->today) : null;
                $enrolments[] = $demo->row(HrCourseEnrolment::class, [
                    'hr_course_id' => $courseId, 'user_id' => $person['id'], 'source' => $mandatory ? 'mandatory' : ($dayOne ? 'day_one' : 'self'),
                    'assigned_on' => $on->toDateString(), 'due_on' => $due?->toDateString(),
                    'started_at' => $started ? $demo->at($on->addDays($demo->rand(0, 3))->min($demo->today)) : null,
                    'completed_at' => $finished === null ? null : $demo->at($finished, 15),
                    'certificate_code' => $done ? strtoupper($demo->code(10)) : null,
                    'last_reminded_on' => $due !== null && ! $done && $due->lessThan($demo->today) ? $demo->today->subDays($demo->rand(1, 6))->toDateString() : null,
                ], $demo->at($on));
                $progressPlan[] = [$courseId, $person['id'], array_slice($stepIds, 0, $stepsDone), $finished ?? $demo->today->subDays(1)];
            }
        }

        $demo->insert('hr_course_enrolments', $enrolments);
        $ids = [];

        foreach (DB::table('hr_course_enrolments')->get(['id', 'hr_course_id', 'user_id']) as $enrolment) {
            $ids[$enrolment->hr_course_id][$enrolment->user_id] = $enrolment->id;
        }

        $progress = [];

        foreach ($progressPlan as [$courseId, $userId, $steps, $on]) {
            foreach ($steps as $stepId) {
                $progress[] = $demo->row(HrCourseStepProgress::class, ['hr_course_enrolment_id' => $ids[$courseId][$userId], 'hr_course_step_id' => $stepId, 'done_at' => $demo->at($on, 14)], $demo->at($on, 14));
            }
        }

        $demo->insert('hr_course_step_progress', $progress);
    }

    private function policies(): void
    {
        $demo = $this->demo;
        $chief = $demo->personas['chief'];
        $people = $demo->active();
        $signatures = [];

        foreach (self::POLICIES as $index => [$title, $summary, $category, $share]) {
            $effective = $demo->today->subMonths(11 - $index)->startOfMonth();
            $policyId = $demo->insertGetId('hr_policies', $demo->row(HrPolicy::class, [
                'title' => $title, 'summary' => $summary, 'category' => $category, 'important' => $index < 3, 'requires_signature' => true,
                'resign_yearly' => $index < 2, 'created_by' => $chief,
            ], $demo->at($effective->subDays(5))));
            $versionId = $demo->insertGetId('hr_policy_versions', $demo->row(HrPolicyVersion::class, [
                'hr_policy_id' => $policyId, 'version_label' => $index === 0 ? $demo->today->year.' edition' : 'Version '.($index % 3 + 1).'.0',
                'effective_on' => $effective->toDateString(), 'created_by' => $chief,
            ], $demo->at($effective->subDays(5))));
            DB::table('hr_policies')->where('id', $policyId)->update(['current_version_id' => $versionId]);

            foreach ($people as $person) {
                if (! $demo->chance($share)) {
                    continue;
                }

                $signed = $effective->max($person['joined'])->addDays($demo->rand(0, 30))->min($demo->today);
                $signatures[] = $demo->row(HrPolicySignature::class, [
                    'hr_policy_id' => $policyId, 'hr_policy_version_id' => $versionId, 'user_id' => $person['id'], 'signed_at' => $demo->at($signed, $demo->rand(9, 17)), 'ip' => '10.20.'.$demo->rand(0, 40).'.'.$demo->rand(2, 250),
                ], $demo->at($signed));
            }
        }

        $demo->insert('hr_policy_signatures', $signatures);
    }

    /** About 120 requests to the HR and IT desks over three months: most resolved or closed, fifteen open, some late. */
    private function helpdesk(): void
    {
        $demo = $this->demo;
        $categories = [
            'payroll_question' => ['Payroll question', 'hr', 8, 3, ['Overtime missing from last month\'s pay', 'Question about the end-of-year bonus', 'Salary certificate shows the old amount']],
            'leave_question' => ['Leave question', 'hr', 8, 2, ['Carried-forward days not showing', 'Can I take leave during probation?', 'Sick leave balance looks wrong']],
            'document_or_letter' => ['Document or letter', 'hr', 8, 3, ['Salary certificate for the bank', 'Experience letter needed', 'No objection letter for travel']],
            'insurance_or_medical' => ['Insurance or medical', 'hr', 8, 5, ['Adding my newborn to the medical cover', 'Claim rejected by the insurer', 'Insurance card not received']],
            'visa_or_immigration' => ['Visa or immigration', 'hr', 8, 5, ['Visa renewal due next month', 'Family visa sponsorship', 'Medical test appointment for the visa']],
            'it_access_or_equipment' => ['IT access or equipment', 'it', 4, 2, ['Laptop is very slow', 'Need access to the finance shared drive', 'Replacement headset', 'Locked out of email']],
            'other' => ['Other', 'hr', 8, 5, ['Parking permit for the new office', 'Question about the referral bonus']],
        ];
        $itTeam = array_keys(array_filter($demo->active(), fn (array $person): bool => $person['dept'] === 'IT' && $person['unit'] === $demo->codes['HOLD'] && $person['persona'] === null));
        $people = array_filter($demo->active(), fn (array $person): bool => $person['type'] !== 'labour' || $demo->chance(0.3));
        $count = $demo->scaled(120, 20);
        $open = $demo->scaled(15, 5);
        $requests = [];

        foreach ($demo->sample($people, $count) as $index => $person) {
            $key = $index === 0 ? 'document_or_letter' : (string) $demo->weighted(['payroll_question' => 18, 'leave_question' => 16, 'document_or_letter' => 20, 'insurance_or_medical' => 10, 'visa_or_immigration' => 10, 'it_access_or_equipment' => 20, 'other' => 6]);
            $person = $index === 0 ? $demo->people[$demo->personas['employee']] : $person;
            [$label, $queue, $hours, $days, $subjects] = $categories[$key];
            $isOpen = $index < $open;
            $raised = $isOpen ? $demo->today->subDays($demo->rand(0, 9))->setTime($demo->rand(8, 16), $demo->rand(0, 59)) : $demo->today->subDays($demo->rand(10, 90))->setTime($demo->rand(8, 16), $demo->rand(0, 59));
            $status = $isOpen ? $demo->pick([HrRequest::OPEN, HrRequest::IN_PROGRESS, HrRequest::IN_PROGRESS, HrRequest::WAITING]) : ($demo->chance(0.7) ? HrRequest::CLOSED : HrRequest::RESOLVED);
            $assignee = $queue === 'it' ? ($itTeam === [] ? null : $demo->pick($itTeam)) : ($demo->hrFor[$person['unit']] ?? $demo->hrFor[$person['company']] ?? $demo->personas['chief']);
            $responseDue = $raised->addHours($hours);
            $resolutionDue = $raised->addDays($days);
            $responded = $status === HrRequest::OPEN ? null : $raised->addHours($demo->chance(0.85) ? $demo->rand(1, $hours) : $hours + $demo->rand(1, 20));
            $resolved = in_array($status, [HrRequest::RESOLVED, HrRequest::CLOSED], true) ? $raised->addHours($demo->chance(0.8) ? $demo->rand(2, $days * 24) : $days * 24 + $demo->rand(4, 60)) : null;
            $lateResolution = $resolved === null ? $resolutionDue->lessThan($demo->today) : $resolved->greaterThan($resolutionDue);
            $lateResponse = $responded === null ? $responseDue->lessThan($demo->today) : $responded->greaterThan($responseDue);
            $requests[] = [$person, $assignee, $raised, $responded, $resolved, $demo->row(HrRequest::class, [
                'user_id' => $person['id'], 'category' => $key, 'category_label' => $label, 'queue' => $queue, 'confidential' => false,
                'subject' => $demo->pick($subjects), 'details' => 'Could you please help with this? Thank you.', 'status' => $status,
                'assignee_id' => $status === HrRequest::OPEN ? null : $assignee, 'response_hours' => $hours, 'resolution_days' => $days,
                'first_response_due_at' => $responseDue->format('Y-m-d H:i:s'), 'first_responded_at' => $responded?->format('Y-m-d H:i:s'),
                'resolution_due_at' => $resolutionDue->format('Y-m-d H:i:s'), 'clock_stopped_at' => $status === HrRequest::WAITING ? $raised->addHours(6)->format('Y-m-d H:i:s') : null,
                'resolved_at' => $resolved?->format('Y-m-d H:i:s'), 'closed_at' => $status === HrRequest::CLOSED ? $resolved?->addDays(3)->format('Y-m-d H:i:s') : null,
                'response_escalated_at' => $lateResponse ? $responseDue->addHour()->format('Y-m-d H:i:s') : null,
                'resolution_escalated_at' => $lateResolution && $status !== HrRequest::WAITING ? $resolutionDue->addHour()->format('Y-m-d H:i:s') : null,
            ], $raised->format('Y-m-d H:i:s'))];
        }

        foreach ($requests as [$person, $assignee, $raised, $responded, $resolved, $row]) {
            $id = $demo->insertGetId('hr_requests', $row);
            $replies = [];

            if ($responded !== null && $assignee !== null) {
                $replies[] = $demo->row(HrRequestReply::class, ['hr_request_id' => $id, 'user_id' => $assignee, 'body' => 'Thanks, we are looking into this and will come back to you shortly.', 'internal' => false], $responded->format('Y-m-d H:i:s'));
            }

            if ($resolved !== null && $assignee !== null) {
                $replies[] = $demo->row(HrRequestReply::class, ['hr_request_id' => $id, 'user_id' => $assignee, 'body' => 'This is done now. Let us know if anything else is needed.', 'internal' => false], $resolved->format('Y-m-d H:i:s'));
            }

            $demo->insert('hr_request_replies', $replies);
        }
    }

    /** The built-in surveys, last quarter's pulse survey (closed, with answers) and this month's (open). */
    private function surveys(): void
    {
        $demo = $this->demo;
        $service = app(Surveys::class);
        $chief = $demo->persona('chief');

        try {
            $service->createDefaults($chief);
        } catch (Throwable $failure) {
            $this->skipped[] = 'Built-in surveys: '.$failure::class.': '.$failure->getMessage();
        }

        $questions = [
            ['type' => HrSurveyQuestion::RATING, 'label' => 'How happy are you at work at the moment?'],
            ['type' => HrSurveyQuestion::RATING, 'label' => 'How well does your manager support you?'],
            ['type' => HrSurveyQuestion::RATING, 'label' => 'How likely are you to recommend Meridian as a place to work?'],
            ['type' => HrSurveyQuestion::YES_NO, 'label' => 'Do you see yourself working here in two years?'],
            ['type' => HrSurveyQuestion::CHOICE, 'label' => 'What would most improve your work?', 'options' => ['Clearer goals', 'Better tools', 'More flexibility', 'Learning and growth', 'Recognition']],
            ['type' => HrSurveyQuestion::TEXT, 'label' => 'Anything else you would like to tell us?', 'is_required' => false],
        ];

        foreach ([[$demo->today->subMonths(3)->startOfMonth()->addDays(6), true], [$demo->today->subDays(6), false]] as [$sent, $closed]) {
            try {
                $survey = $service->create([
                    'title' => 'Pulse survey, '.$sent->format('F Y'), 'intro' => 'Six quick questions. Your answers are anonymous.', 'kind' => 'pulse', 'is_anonymous' => true,
                ], $questions, $chief);
            } catch (Throwable $failure) {
                $this->skipped[] = 'Pulse survey: '.$failure::class.': '.$failure->getMessage();

                continue;
            }

            DB::table('hr_surveys')->where('id', $survey->id)->update(['created_at' => $demo->at($sent->subDays(2)), 'updated_at' => $demo->at($sent->subDays(2))]);
            $this->pulse($survey, $sent, $closed);
        }
    }

    private function pulse(HrSurvey $survey, CarbonImmutable $sent, bool $closed): void
    {
        $demo = $this->demo;
        $questions = HrSurveyQuestion::query()->where('survey_id', $survey->id)->orderBy('position')->get();
        $invited = array_filter($demo->active(), fn (array $person): bool => $person['joined']->lessThan($sent));
        $share = $closed ? 0.72 : 0.38;
        $key = 'pulse-'.$survey->id.'-'.$sent->format('Ymd');
        $invitations = [];
        $responders = 0;

        foreach ($invited as $person) {
            $answered = $person['persona'] === 'employee' ? false : $demo->chance($share);
            $responders += $answered ? 1 : 0;
            $invitations[] = $demo->row(HrSurveyInvitation::class, [
                'survey_id' => $survey->id, 'user_id' => $person['id'], 'about_user_id' => null, 'send_key' => $key, 'sent_on' => $sent->toDateString(),
                'closes_on' => $sent->addDays(14)->toDateString(), 'answered' => $answered, 'sent_by' => $demo->personas['chief'],
            ], $demo->at($sent));
        }

        $demo->insert('hr_survey_invitations', $invitations);
        $comments = ['More flexibility on working from home would help.', 'Great team, but too many meetings.', 'I would like clearer career paths.', 'The new laptop rollout was really good.', 'Please fix the parking at the head office.', 'Thank you for the wellness allowance.'];

        for ($i = 0; $i < $responders; $i++) {
            $on = $sent->addDays($demo->rand(0, $closed ? 13 : 5))->min($demo->today);
            $responseId = $demo->insertGetId('hr_survey_responses', $demo->row(HrSurveyResponse::class, ['survey_id' => $survey->id, 'invitation_id' => null, 'responded_on' => $on->toDateString()], $demo->at($on)));
            $mood = $demo->bell(3.7, 0.7);
            $answers = [];

            foreach ($questions as $question) {
                [$value, $body] = match ($question->type) {
                    HrSurveyQuestion::RATING => [(string) max(1, min(5, (int) round($mood + $demo->pick([-1, 0, 0, 0, 1])))), null],
                    HrSurveyQuestion::YES_NO => [$mood >= 3.2 || $demo->chance(0.3) ? 'yes' : 'no', null],
                    HrSurveyQuestion::CHOICE => [(string) $demo->pick($question->options ?? ['']), null],
                    default => [null, $demo->chance(0.25) ? $demo->pick($comments) : null],
                };

                if ($value === null && $body === null) {
                    continue;
                }

                $answers[] = $demo->row(HrSurveyAnswer::class, ['response_id' => $responseId, 'question_id' => $question->id, 'value' => $value, 'body' => $body], $demo->at($on));
            }

            $demo->insert('hr_survey_answers', $answers);
        }
    }

    /** Thank-yous between colleagues, suggestions, announcements and this quarter's award round. */
    private function recognition(): void
    {
        $demo = $this->demo;
        $values = ['Customers first', 'One team', 'Own it', 'Do the right thing', 'Keep learning'];
        $messages = [
            'Thank you for staying late to get the shipment out for the customer.', 'Your help with the month-end close made all the difference.',
            'Brilliant presentation to the client today.', 'Thanks for covering my calls while I was away.', 'You turned a difficult complaint into a happy customer.',
            'Thank you for training the new joiners so patiently.', 'Great work fixing the system issue before anyone noticed.', 'Thanks for always being ready to help the team.',
        ];
        $people = array_values($demo->active());
        $thanks = [];
        $sara = $demo->people[$demo->personas['manager']];
        $daniel = $demo->people[$demo->personas['employee']];
        $thanks[] = $demo->row(HrThanks::class, ['from_user_id' => $sara['id'], 'to_user_id' => $daniel['id'], 'value' => 'Customers first', 'message' => 'Thank you for winning back the account this month. Great persistence.'], $demo->at($demo->today->subDays(3), 16));

        for ($i = 1; $i < $demo->scaled(80, 12); $i++) {
            $from = $demo->pick($people);
            $team = array_values(array_filter($people, fn (array $person): bool => $person['unit'] === $from['unit'] && $person['id'] !== $from['id']));
            $to = $team === [] ? $demo->pick($people) : $demo->pick($team);

            if ($to['id'] === $from['id']) {
                continue;
            }

            $thanks[] = $demo->row(HrThanks::class, ['from_user_id' => $from['id'], 'to_user_id' => $to['id'], 'value' => $demo->pick($values), 'message' => $demo->pick($messages)], $demo->at($demo->today->subDays($demo->rand(0, 120)), $demo->rand(9, 17)));
        }

        $demo->insert('hr_thanks', $thanks);

        $suggestions = [
            ['A quiet room on each floor for focused work.', 'in_progress', 'Good idea. Facilities are pricing two rooms at the head office.'],
            ['Let us carry forward more than ten days of leave.', 'noted', 'Thanks. We will look at this in the leave policy review.'],
            ['Monthly lunch-and-learn sessions run by colleagues.', 'done', 'Started in October. See the Learning page for the schedule.'],
            ['Shuttle bus from the metro station to the warehouse.', 'new', null],
            ['Offer Arabic lessons to new joiners.', 'new', null],
            ['Recognise long service at 5, 10 and 15 years.', 'noted', 'We will propose this with next year\'s budget.'],
            ['Healthier food options in the canteen.', 'in_progress', 'Trialling a new caterer from next month.'],
            ['A buddy for every new joiner, not just some.', 'done', 'Every onboarding checklist now names a buddy.'],
            ['Allow flexible start times between 7 and 10.', 'new', null],
            ['Publish the salary ranges for each grade.', 'noted', 'We are preparing this for the UK first.'],
        ];
        $rows = [];

        foreach (array_slice($suggestions, 0, $demo->scaled(10, 5)) as [$body, $status, $reply]) {
            $posted = $demo->today->subDays($demo->rand(3, 150));
            $rows[] = $demo->row(HrSuggestion::class, ['body' => $body, 'posted_on' => $posted->toDateString(), 'status' => $status, 'reply' => $reply, 'replied_by' => $reply === null ? null : $demo->personas['chief'], 'replied_on' => $reply === null ? null : $posted->addDays(5)->min($demo->today)->toDateString()], $demo->at($posted));
        }

        $demo->insert('hr_suggestions', $rows);
        $demo->insert('hr_announcements', [
            $demo->row(HrAnnouncement::class, ['title' => 'Public holidays for next year are published', 'body' => 'The holiday calendar for every country is on the Calendar page. Plan your leave early.', 'is_pinned' => true, 'expires_on' => $demo->today->addMonths(1)->toDateString(), 'created_by' => $demo->personas['chief']], $demo->at($demo->today->subDays(4))),
            $demo->row(HrAnnouncement::class, ['title' => 'Performance review: calibration under way', 'body' => 'Managers have submitted their ratings. Calibration finishes this month and ratings are shared in January.', 'is_pinned' => false, 'expires_on' => $demo->today->addDays(20)->toDateString(), 'created_by' => $demo->personas['chief']], $demo->at($demo->today->subDays(8))),
            $demo->row(HrAnnouncement::class, ['title' => 'Welcome to our new colleagues', 'body' => 'A warm welcome to everyone who joined this month across the group.', 'is_pinned' => false, 'expires_on' => $demo->today->addDays(10)->toDateString(), 'created_by' => $demo->personas['country']], $demo->at($demo->today->subDays(12))),
            $demo->row(HrAnnouncement::class, ['title' => 'New medical insurance cards', 'body' => 'Cards for the new policy year are being issued in the UAE and Saudi Arabia. HR will hand them out by department.', 'is_pinned' => false, 'expires_on' => null, 'created_by' => $demo->personas['country']], $demo->at($demo->today->subDays(30))),
        ]);

        $quarterStart = $demo->today->firstOfQuarter();
        $windowId = $demo->insertGetId('hr_award_windows', $demo->row(HrAwardWindow::class, ['name' => 'Star of the quarter, Q'.$demo->today->quarter.' '.$demo->today->year, 'opens_on' => $quarterStart->toDateString(), 'closes_on' => $demo->today->addDays(10)->toDateString(), 'created_by' => $demo->personas['chief']], $demo->at($quarterStart)));
        $nominations = [];

        foreach ($demo->sample($people, $demo->scaled(18, 4)) as $nominee) {
            $nominator = $demo->pick($people);

            if ($nominator['id'] === $nominee['id']) {
                continue;
            }

            $status = (string) $demo->weighted([HrAwardNomination::PENDING => 50, HrAwardNomination::VALIDATED => 40, HrAwardNomination::REJECTED => 10]);
            $nominations[] = $demo->row(HrAwardNomination::class, [
                'window_id' => $windowId, 'nominator_id' => $nominator['id'], 'nominee_id' => $nominee['id'], 'reason' => $demo->pick($messages),
                'status' => $status, 'is_winner' => false, 'decided_by' => $status === HrAwardNomination::PENDING ? null : $demo->personas['chief'],
                'decided_at' => $status === HrAwardNomination::PENDING ? null : $demo->at($demo->today->subDays($demo->rand(1, 10))),
            ], $demo->at($demo->today->subDays($demo->rand(5, 40))));
        }

        $demo->insert('hr_award_nominations', $nominations);
    }

    /**
     * About ten unread notices for each persona about things that are really waiting for them, sent through the real
     * notification channel (the database only), dated over the last two weeks.
     */
    public function notices(): void
    {
        $demo = $this->demo;
        $today = $demo->today;
        $plan = [
            'chief' => [
                [HrNotice::PAYROLL_CHECK, 'Payroll waiting to be checked', 'Meridian Gulf Trading LLC, '.$today->format('F Y').', prepared by Layla Haddad.', 'hr.payroll.index'],
                [HrNotice::MOVEMENT_WAITING, 'Promotions waiting for approval', 'Six promotions effective '.$today->addMonthNoOverflow()->startOfMonth()->format('j M Y').' wait for you.', 'hr.movements.index'],
                [HrNotice::APPRAISAL_STEP, 'Calibration: ratings at HR level', 'Ratings from several departments are ready for the final HR review.', 'hr.performance.index'],
                [HrNotice::REQUISITION_WAITING, 'Requisitions waiting for approval', 'New roles in the UAE and India wait for HR approval.', 'hr.hiring.index'],
                [HrNotice::DOCUMENT_EXPIRING, 'Documents expiring soon', 'Passports, visas and IDs expire within 60 days across the group.', 'hr.people.index'],
                [HrNotice::RESIGNATION_SUBMITTED, 'New resignation', 'A resignation in Meridian Arabia waits for the manager.', 'hr.exits.index'],
                [HrNotice::REQUEST_LATE, 'Requests past their deadline', 'Some requests to the HR desk are past their resolution time.', 'hr.requests.index'],
                [HrNotice::COMP_REVIEW_OPEN, 'UK pay review opened', 'Managers have been asked for their recommendations.', 'hr.rewards.index'],
                [HrNotice::REPORT_READY, 'Monthly headcount report', 'The headcount report for last month is ready.', 'hr.reports.index'],
                [HrNotice::SURVEY_WAITING, 'Pulse survey running', 'The pulse survey closes in a week. About a third have answered.', 'hr.surveys.index'],
            ],
            'country' => [
                [HrNotice::LEAVE_REQUESTED, 'Leave waiting for HR', 'Team members whose manager has left need a decision on their leave.', 'hr.index'],
                [HrNotice::ATTENDANCE_EXPLAIN_REQUESTED, 'Attendance explanations', 'Late arrivals at the Dubai office have been explained.', 'hr.attendance.index'],
                [HrNotice::DOCUMENT_EXPIRING, 'UAE documents expiring', 'Visas and Emirates IDs expire within 60 days.', 'hr.people.index'],
                [HrNotice::CHANGE_REQUESTED, 'Bank details change', 'Daniel Okafor asked to change his bank details.', 'hr.movements.index'],
                [HrNotice::RESIGNATION_SUBMITTED, 'Resignation acknowledged', 'A resignation in the UAE waits for HR to agree the last day.', 'hr.exits.index'],
                [HrNotice::PROBATION_ENDING, 'Probation ending', 'Probation ends this month for new joiners in the UAE.', 'hr.people.index'],
                [HrNotice::REQUEST_RAISED, 'New request: salary certificate', 'A salary certificate for the bank has been requested.', 'hr.requests.index'],
                [HrNotice::MOVEMENT_WAITING, 'Promotion waiting', 'A promotion in Abu Dhabi waits for approval.', 'hr.movements.index'],
                [HrNotice::TASK_ASSIGNED, 'Onboarding steps for you', 'New joiners in the UAE have onboarding steps due this week.', 'hr.index'],
            ],
            'company' => [
                [HrNotice::RESIGNATION_SUBMITTED, 'New resignation', 'A resignation in Riyadh waits for the manager.', 'hr.exits.index'],
                [HrNotice::DOCUMENT_EXPIRING, 'Iqamas and passports expiring', 'Documents expire within 60 days in Meridian Arabia.', 'hr.people.index'],
                [HrNotice::REQUISITION_DECIDED, 'Requisition approved', 'Key Account Manager, Riyadh, is approved.', 'hr.hiring.index'],
                [HrNotice::INTERVIEW_ASSIGNED, 'Interview booked', 'An interview for the Accountant role is booked.', 'hr.hiring.index'],
                [HrNotice::REQUEST_RAISED, 'New request', 'A visa renewal question has been raised.', 'hr.requests.index'],
                [HrNotice::TASK_ASSIGNED, 'Onboarding steps', 'Onboarding steps are due for a new joiner in Riyadh.', 'hr.index'],
                [HrNotice::APPRAISAL_STEP, 'Calibration', 'Ratings in Meridian Arabia have moved to the head of department.', 'hr.performance.index'],
                [HrNotice::MOVEMENT_WAITING, 'Promotion waiting', 'A promotion in Riyadh waits for approval.', 'hr.movements.index'],
            ],
            'viewer' => [
                [HrNotice::REPORT_READY, 'UK headcount report', 'Last month\'s headcount for the UK is ready.', 'hr.reports.index'],
                [HrNotice::COMP_REVIEW_OPEN, 'UK pay review', 'Your recommendations for your direct reports are open.', 'hr.rewards.index'],
                [HrNotice::APPRAISAL_STEP, 'Ratings to review', 'Ratings for your team are at the second-level review.', 'hr.performance.index'],
                [HrNotice::TRAVEL_WAITING, 'Trip waiting for approval', 'A trip to Frankfurt waits for your approval.', 'hr.travel.index'],
                [HrNotice::ANNOUNCEMENT, 'Public holidays published', 'Next year\'s holiday calendar is on the Calendar page.', 'hr.calendar.index'],
                [HrNotice::THANKED, 'Someone thanked you: One team', 'Thanks for the support on the Manchester launch.', 'hr.recognition.index'],
                [HrNotice::POLICY_TO_SIGN, 'Policy to sign', 'Please read and sign the social media policy.', 'hr.policies.index'],
                [HrNotice::COURSE_ASSIGNED, 'Course assigned', 'Data protection in practice is on your learning list.', 'hr.learning.index'],
            ],
            'manager' => [
                [HrNotice::APPRAISAL_STEP, 'Ratings waiting for you', 'Eight ratings for your team wait for your calibration.', 'hr.performance.index'],
                [HrNotice::TRAVEL_WAITING, 'Trip waiting for approval', 'Daniel Okafor asked to travel for customer visits.', 'hr.travel.index'],
                [HrNotice::ATTENDANCE_EXPLAIN_REQUESTED, 'Late arrival explained', 'Someone on your team explained a late arrival.', 'hr.attendance.index'],
                [HrNotice::COURSE_OVERDUE, 'Team course overdue', 'Two people on your team are late with Information security essentials.', 'hr.learning.index'],
                [HrNotice::ANNOUNCEMENT, 'Calibration under way', 'Ratings are shared in January.', 'hr.index'],
                [HrNotice::SURVEY_WAITING, 'Pulse survey', 'Six quick questions, anonymous.', 'hr.surveys.index'],
                [HrNotice::POLICY_TO_SIGN, 'Policy to sign', 'Please sign the travel and expenses policy.', 'hr.policies.index'],
                [HrNotice::THANKED, 'Someone thanked you: Own it', 'Thanks for stepping in on the key account review.', 'hr.recognition.index'],
            ],
            'employee' => [
                [HrNotice::THANKED, 'Sara Lindqvist thanked you: Customers first', 'Thank you for winning back the account this month.', 'hr.recognition.index'],
                [HrNotice::COURSE_ASSIGNED, 'Mandatory course', 'Code of conduct and anti-bribery is due soon.', 'hr.learning.index'],
                [HrNotice::POLICY_TO_SIGN, 'Policy to sign', 'Please read and sign the remote and hybrid working policy.', 'hr.policies.index'],
                [HrNotice::SURVEY_WAITING, 'Pulse survey', 'Six quick questions. Your answers are anonymous.', 'hr.surveys.index'],
                [HrNotice::REQUEST_REPLY, 'Reply to your request', 'HR replied about your salary certificate.', 'hr.requests.index'],
                [HrNotice::ANNOUNCEMENT, 'Public holidays published', 'Plan next year\'s leave early.', 'hr.calendar.index'],
                [HrNotice::APPRAISAL_PHASE, 'Your review', 'Your manager has submitted your rating. It is shared in January.', 'hr.performance.index'],
                [HrNotice::TRAVEL_WAITING, 'Trip sent for approval', 'Your trip request is with Sara Lindqvist.', 'hr.travel.index'],
            ],
            'admin' => [
                [HrNotice::PAYROLL_CHECK, 'Payroll waiting to be checked', 'This month\'s run for the UAE waits for a second person.', 'hr.payroll.index'],
                [HrNotice::REWARDS_APPROVAL, 'Approval needed', 'Salary ranges and reward items wait for a second person.', 'hr.rewards.index'],
                [HrNotice::REPORT_READY, 'Monthly headcount report', 'The group headcount report is ready.', 'hr.reports.index'],
                [HrNotice::EXIT_ACCOUNT_DISABLED, 'Accounts disabled', 'Accounts of leavers were disabled on their last day.', 'hr.exits.index'],
                [HrNotice::ANNOUNCEMENT, 'Public holidays published', 'The calendar for every country is ready.', 'hr.calendar.index'],
                [HrNotice::POLICY_TO_SIGN, 'Policy to sign', 'Please sign the information security policy.', 'hr.policies.index'],
                [HrNotice::COURSE_ASSIGNED, 'Mandatory course', 'Information security essentials is on your list.', 'hr.learning.index'],
                [HrNotice::SURVEY_WAITING, 'Pulse survey', 'Six quick questions, anonymous.', 'hr.surveys.index'],
            ],
        ];

        foreach ($plan as $key => $notices) {
            $user = User::query()->findOrFail($demo->personas[$key]);

            foreach ($notices as $index => [$kind, $title, $body, $route]) {
                $user->notify(new HrNotice($kind, $title, $body, route($route)));
            }

            $ids = DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->pluck('id')->all();

            foreach (array_reverse($ids) as $age => $id) {
                $at = $demo->at($today->subDays(intdiv($age * 14, max(1, count($ids)))), 9 + $age % 8);
                DB::table('notifications')->where('id', $id)->update(['created_at' => $at, 'updated_at' => $at]);
            }
        }
    }
}
