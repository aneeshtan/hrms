<?php

namespace App\Hr\Engage;

use App\Audit\AuditLogger;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Policies\Audience;
use App\Models\EmployeeProfile;
use App\Models\HrSurvey;
use App\Models\HrSurveyAnswer;
use App\Models\HrSurveyInvitation;
use App\Models\HrSurveyQuestion;
use App\Models\HrSurveyResponse;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Staff surveys. HR defines a survey and sends it; each send to a person is an invitation, kept once. A person
 * answers an invitation once and cannot change it.
 *
 * An anonymous survey keeps who answered and what was answered apart: the invitation only flips to "answered" (no
 * time), and the response is stored with no invitation, no person and only the date. Its results stay hidden until
 * MIN_ANONYMOUS responses exist, so a small group cannot be read person by person.
 *
 * The onboarding and exit surveys are sent by themselves; one made for a company, country or department is sent only
 * to joiners and leavers inside it, and a leaver gets the most specific exit survey that covers them.
 */
final class Surveys
{
    /** Results of an anonymous survey are shown from this many responses. */
    public const MIN_ANONYMOUS = 5;

    /** An automatic survey stays open this many days. */
    public const AUTO_OPEN_DAYS = 30;

    /** A day-30 or day-90 send missed by the daily run is still made within this many days. */
    public const CATCH_UP_DAYS = 14;

    public const EXIT_REASONS = ['Better pay', 'Career growth', 'Manager', 'Workload', 'Relocation', 'Personal', 'Other'];

    /** The kinds sent by themselves each morning: only HR for the whole group makes them. */
    public const AUTOMATIC_KINDS = [...HrSurvey::ONBOARDING_KINDS, HrSurvey::EXIT];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Audience $audience,
    ) {}

    /**
     * @param  array{title: string, intro?: string|null, kind: string, is_anonymous?: bool, send_day?: int|null, department_id?: int|string|null, country_code?: string|null, company_id?: int|string|null}  $input
     * @param  list<array{type: string, label: string, options?: list<string>|null, is_required?: bool}>  $questions
     */
    public function create(array $input, array $questions, User $actor): HrSurvey
    {
        if ($questions === []) {
            throw new LeaveDenied('Give the survey at least one question.');
        }

        foreach ($questions as $question) {
            if ($question['type'] === HrSurveyQuestion::CHOICE && count($question['options'] ?? []) < 2) {
                throw new LeaveDenied('Give "'.$question['label'].'" at least two choices, separated by commas.');
            }
        }

        $onboarding = in_array($input['kind'], HrSurvey::ONBOARDING_KINDS, true);

        $survey = DB::transaction(function () use ($input, $questions, $actor, $onboarding): HrSurvey {
            $survey = HrSurvey::query()->create([
                'title' => $input['title'],
                'intro' => $input['intro'] ?? null,
                'kind' => $input['kind'],
                'is_anonymous' => (bool) ($input['is_anonymous'] ?? false),
                'send_day' => $onboarding ? ($input['send_day'] ?? 30) : null,
                'department_id' => ($input['department_id'] ?? '') === '' ? null : (int) $input['department_id'],
                'country_code' => ($input['country_code'] ?? '') === '' ? null : strtoupper((string) $input['country_code']),
                'company_id' => ($input['company_id'] ?? '') === '' ? null : (int) $input['company_id'],
                'created_by' => $actor->id,
            ]);

            foreach (array_values($questions) as $position => $question) {
                $survey->questions()->create([
                    'position' => $position + 1,
                    'type' => $question['type'],
                    'label' => $question['label'],
                    'options' => $question['type'] === HrSurveyQuestion::CHOICE ? array_values($question['options'] ?? []) : null,
                    'is_required' => (bool) ($question['is_required'] ?? true),
                ]);
            }

            return $survey;
        });

        $this->audit->record('hr_survey_created', $actor, 'hr_survey', $survey->id, null, ['title' => $survey->title, 'kind' => $survey->kind, 'anonymous' => $survey->is_anonymous]);

        return $survey;
    }

    /** The built-in onboarding and exit surveys, made in one go when HR has none yet. */
    public function createDefaults(User $actor): int
    {
        if (HrSurvey::query()->exists()) {
            throw new LeaveDenied('The built-in surveys are only added while there are no surveys.');
        }

        $rating = fn (string $label): array => ['type' => HrSurveyQuestion::RATING, 'label' => $label];
        $yesNo = fn (string $label): array => ['type' => HrSurveyQuestion::YES_NO, 'label' => $label];
        $text = fn (string $label): array => ['type' => HrSurveyQuestion::TEXT, 'label' => $label, 'is_required' => false];

        $defaults = [
            [['title' => 'Your first 30 days', 'kind' => HrSurvey::JOINER, 'send_day' => 30, 'intro' => 'You have been with us for a month. Tell us how it is going so we can put right anything that is missing.'], [
                $rating('How welcome did you feel in your first weeks?'),
                $rating('How clear is what is expected of you in your role?'),
                $yesNo('Do you have the tools and access you need to do your work?'),
                $yesNo('Has your buddy been helpful?'),
                $text('What would have made your first month better?'),
            ]],
            [['title' => 'Your first 90 days', 'kind' => HrSurvey::JOINER, 'send_day' => 90, 'intro' => 'Three months in. A few questions on how you have settled.'], [
                $rating('How well does the job match what you were told when you joined?'),
                $rating('How supported do you feel by your manager?'),
                $rating('How likely are you to recommend us as a place to work?'),
                $yesNo('Do you see yourself here in a year?'),
                $text('What should we change for the next new joiner?'),
            ]],
            [['title' => 'Buddy check-in, day 30', 'kind' => HrSurvey::BUDDY, 'send_day' => 30, 'intro' => 'You are the buddy of a colleague who joined a month ago. Tell us how they are settling.'], [
                $rating('How well is your colleague settling into the team?'),
                $yesNo('Did you have enough time to support them?'),
                $text('Is there anything they still need help with?'),
            ]],
            [['title' => 'Manager review, day 90', 'kind' => HrSurvey::MANAGER, 'send_day' => 90, 'intro' => 'Someone on your team joined three months ago. Tell us how they are doing.'], [
                $rating('How well is your new team member performing against what you expected?'),
                $rating('How well have they fitted into the team?'),
                $yesNo('Do they need any further training or support?'),
                $text('What further support or training would help them?'),
            ]],
            [['title' => 'Exit survey', 'kind' => HrSurvey::EXIT, 'intro' => 'We are sorry to see you go. Your answers help us do better for the people who stay.'], [
                ['type' => HrSurveyQuestion::CHOICE, 'label' => 'What is your main reason for leaving?', 'options' => self::EXIT_REASONS],
                $yesNo('Would you recommend us as a place to work?'),
                $text('What should we change?'),
            ]],
        ];

        foreach ($defaults as [$survey, $questions]) {
            $this->create($survey, $questions, $actor);
        }

        return count($defaults);
    }

    /** A survey nobody was sent can still be removed. */
    public function delete(HrSurvey $survey, User $actor): void
    {
        if ($survey->invitations()->exists()) {
            throw new LeaveDenied('This survey was already sent, so it is kept with its answers.');
        }

        $survey->delete();
        $this->audit->record('hr_survey_deleted', $actor, 'hr_survey', $survey->id, ['title' => $survey->title]);
    }

    /**
     * Sends a survey to these people. Someone already sent it today is not sent it again.
     *
     * @param  Collection<int, User>  $people
     * @return int How many people were sent it.
     */
    public function send(HrSurvey $survey, Collection $people, CarbonImmutable $closesOn, User $actor): int
    {
        $today = LeaveDesk::today();

        if ($closesOn->lt($today)) {
            throw new LeaveDenied('The closing date cannot be in the past.');
        }

        $sent = 0;

        foreach ($people as $person) {
            $sent += (int) $this->invite($survey, $person, 'manual-'.$today->format('Ymd'), $today, $closesOn, null, $actor);
        }

        $this->audit->record('hr_survey_sent', $actor, 'hr_survey', $survey->id, null, ['people' => $sent, 'closes_on' => $closesOn->toDateString()]);

        return $sent;
    }

    /**
     * The daily automatic sends: onboarding surveys a set number of days after joining, to the joiner, their buddy or
     * their manager, and the exit survey to someone who has resigned or has a last working day.
     *
     * @return int The number of surveys sent.
     */
    public function sendDue(CarbonImmutable $today): int
    {
        $sent = 0;
        $closesOn = $today->addDays(self::AUTO_OPEN_DAYS);

        foreach (HrSurvey::query()->whereIn('kind', HrSurvey::ONBOARDING_KINDS)->whereNotNull('send_day')->get() as $survey) {
            $due = $today->subDays((int) $survey->send_day);

            $profiles = EmployeeProfile::query()
                ->when($this->hasAudience($survey), fn ($query) => $query->whereIn('user_id', $this->audience->constrainToAudience(User::query()->select('users.id'), $survey)))
                ->whereNotNull('joined_on')
                ->whereDate('joined_on', '<=', $due->toDateString())
                ->whereDate('joined_on', '>=', $due->subDays(self::CATCH_UP_DAYS)->toDateString())
                ->whereNull('resigned_on')
                ->whereNull('left_on')
                ->with('user.reportsTo', 'buddy')
                ->get();

            foreach ($profiles as $profile) {
                $joiner = $profile->user;

                if ($joiner === null || ! $joiner->is_active) {
                    continue;
                }

                $recipient = match ($survey->kind) {
                    HrSurvey::BUDDY => $profile->buddy,
                    HrSurvey::MANAGER => $joiner->reportsTo,
                    default => $joiner,
                };

                if ($recipient === null || ! $recipient->is_active) {
                    continue;
                }

                $sent += (int) $this->invite($survey, $recipient, 'auto-'.$joiner->id, $today, $closesOn, $recipient->id === $joiner->id ? null : $joiner);
            }
        }

        $exitSurveys = HrSurvey::query()->where('kind', HrSurvey::EXIT)->orderBy('id')->get();

        if ($exitSurveys->isNotEmpty()) {
            $alreadyAsked = HrSurveyInvitation::query()->whereIn('survey_id', $exitSurveys->modelKeys())->pluck('user_id')->all();

            $leavers = EmployeeProfile::query()
                ->where(fn ($q) => $q->whereNotNull('resigned_on')->orWhereNotNull('left_on'))
                ->whereNotIn('user_id', $alreadyAsked)
                ->with('user')
                ->get();

            $leavers = $leavers->filter(fn (EmployeeProfile $profile): bool => (bool) $profile->user?->is_active);
            $covered = $exitSurveys->mapWithKeys(fn (HrSurvey $survey): array => [$survey->id => $this->hasAudience($survey)
                ? array_flip($this->audience->constrainToAudience(User::query()->whereIn('users.id', $leavers->pluck('user_id'))->select('users.id'), $survey)->pluck('users.id')->all())
                : null]);
            $bySpecificity = $exitSurveys->sortBy([fn (HrSurvey $a, HrSurvey $b): int => $this->specificity($b) <=> $this->specificity($a), ['id', 'asc']])->values();

            foreach ($leavers as $profile) {
                $survey = $bySpecificity->first(fn (HrSurvey $survey): bool => $covered[$survey->id] === null || isset($covered[$survey->id][$profile->user_id]));

                if ($survey !== null) {
                    $sent += (int) $this->invite($survey, $profile->user, 'exit', $today, $closesOn);
                }
            }
        }

        return $sent;
    }

    /**
     * The surveys still open for this person.
     *
     * @return Collection<int, HrSurveyInvitation>
     */
    public function waitingFor(User $person, CarbonImmutable $today): Collection
    {
        return HrSurveyInvitation::query()
            ->where('user_id', $person->id)
            ->where('answered', false)
            ->where(fn ($q) => $q->whereNull('closes_on')->orWhereDate('closes_on', '>=', $today->toDateString()))
            ->with('survey', 'about:id,name')
            ->orderBy('closes_on')
            ->get();
    }

    /**
     * Stores a person's answers. They answer once; nothing can be changed afterwards.
     *
     * @param  array<int|string, mixed>  $answers  Keyed by question id.
     */
    public function answer(HrSurveyInvitation $invitation, array $answers, User $actor): void
    {
        $today = LeaveDesk::today();

        if ($invitation->user_id !== $actor->id) {
            throw new LeaveDenied('This survey was sent to someone else.');
        }

        if ($invitation->answered) {
            throw new LeaveDenied('You have already answered this survey. Answers cannot be changed.');
        }

        if (! $invitation->isOpen($today)) {
            throw new LeaveDenied('This survey has closed.');
        }

        $survey = $invitation->survey;
        $rows = [];

        foreach ($survey->questions as $question) {
            $given = trim((string) ($answers[$question->id] ?? ''));

            if ($given === '') {
                if ($question->is_required) {
                    throw new LeaveDenied('Please answer: '.$question->label);
                }

                continue;
            }

            if ($question->type === HrSurveyQuestion::TEXT) {
                $rows[] = ['question_id' => $question->id, 'value' => null, 'body' => mb_substr($given, 0, 2000)];

                continue;
            }

            if (! in_array($given, $question->choices(), true)) {
                throw new LeaveDenied('Pick one of the given answers for: '.$question->label);
            }

            $rows[] = ['question_id' => $question->id, 'value' => $given, 'body' => null];
        }

        DB::transaction(function () use ($invitation, $survey, $rows, $today): void {
            $claimed = HrSurveyInvitation::query()->whereKey($invitation->id)->where('answered', false)->update(['answered' => true]);

            if ($claimed === 0) {
                throw new LeaveDenied('You have already answered this survey. Answers cannot be changed.');
            }

            $response = HrSurveyResponse::query()->create([
                'survey_id' => $survey->id,
                'invitation_id' => $survey->is_anonymous ? null : $invitation->id,
                'responded_on' => $today,
            ]);

            foreach ($rows as $row) {
                $response->answers()->create($row);
            }
        });

        // An audit entry would name the person and the minute, so an anonymous answer leaves none.
        if (! $survey->is_anonymous) {
            $this->audit->record('hr_survey_answered', $actor, 'hr_survey', $survey->id);
        }
    }

    /**
     * What HR reads: the response rate and, per question, the average and spread of ratings, the count of each
     * choice and the free texts. For an anonymous survey with fewer than MIN_ANONYMOUS responses only the rate is
     * given, and its free texts are never in the order they were written.
     *
     * @return array{invited: int, answered: int, rate: int, responses: int, hidden: bool, questions: list<array{question: HrSurveyQuestion, answers: int, average: float|null, counts: array<string, int>, texts: list<string>}>}
     */
    public function results(HrSurvey $survey): array
    {
        $invited = $survey->invitations()->count();
        $answered = $survey->invitations()->where('answered', true)->count();
        $responses = $survey->responses()->count();
        $hidden = $survey->is_anonymous && $responses < self::MIN_ANONYMOUS;
        $questions = [];

        if (! $hidden) {
            $answers = HrSurveyAnswer::query()
                ->whereIn('response_id', $survey->responses()->select('id'))
                ->get()
                ->groupBy('question_id');

            foreach ($survey->questions as $question) {
                $given = $answers->get($question->id, collect());
                $counts = [];
                $texts = [];
                $average = null;

                if ($question->type === HrSurveyQuestion::TEXT) {
                    $texts = $given->pluck('body')->filter()->values()->all();

                    if ($survey->is_anonymous) {
                        sort($texts);
                    }
                } else {
                    $counts = array_fill_keys($question->choices(), 0);

                    foreach ($given as $answer) {
                        $counts[(string) $answer->value] = ($counts[(string) $answer->value] ?? 0) + 1;
                    }

                    if ($question->type === HrSurveyQuestion::RATING && $given->isNotEmpty()) {
                        $average = round($given->avg(fn (HrSurveyAnswer $answer): int => (int) $answer->value), 1);
                    }
                }

                $questions[] = ['question' => $question, 'answers' => $given->count(), 'average' => $average, 'counts' => $counts, 'texts' => $texts];
            }
        }

        return [
            'invited' => $invited,
            'answered' => $answered,
            'rate' => $invited === 0 ? 0 : (int) round($answered / $invited * 100),
            'responses' => $responses,
            'hidden' => $hidden,
            'questions' => $questions,
        ];
    }

    /**
     * Why people left over the last 12 months: the answers to the first choice question of each exit survey. An
     * anonymous exit survey counts only once it has MIN_ANONYMOUS responses in that time.
     *
     * @return array<string, int> Reason and count, most common first.
     */
    public function exitThemes(CarbonImmutable $today): array
    {
        $since = $today->subMonthsNoOverflow(12)->toDateString();
        $themes = [];

        foreach (HrSurvey::query()->where('kind', HrSurvey::EXIT)->with('questions')->get() as $survey) {
            $question = $survey->questions->firstWhere('type', HrSurveyQuestion::CHOICE);

            if ($question === null) {
                continue;
            }

            $recent = $survey->responses()->whereDate('responded_on', '>=', $since);

            if ($survey->is_anonymous && (clone $recent)->count() < self::MIN_ANONYMOUS) {
                continue;
            }

            $counts = HrSurveyAnswer::query()
                ->where('question_id', $question->id)
                ->whereIn('response_id', $recent->select('id'))
                ->whereNotNull('value')
                ->selectRaw('value, count(*) as total')
                ->groupBy('value')
                ->pluck('total', 'value');

            foreach ($counts as $reason => $total) {
                $themes[(string) $reason] = ($themes[(string) $reason] ?? 0) + (int) $total;
            }
        }

        arsort($themes);

        return $themes;
    }

    /** Whether the survey is made for part of the group: a company, a country or a department. */
    private function hasAudience(HrSurvey $survey): bool
    {
        return $this->specificity($survey) > 0;
    }

    /** How narrow a survey's audience is: a company before a country, either before the whole group; a department narrows further. */
    private function specificity(HrSurvey $survey): int
    {
        return ($survey->company_id !== null ? 4 : (($survey->country_code ?? '') !== '' ? 2 : 0)) + ($survey->department_id !== null ? 1 : 0);
    }

    /** Records the invitation once and tells the person in the bell. False when it was already sent. */
    private function invite(HrSurvey $survey, User $person, string $key, CarbonImmutable $today, CarbonImmutable $closesOn, ?User $about = null, ?User $actor = null): bool
    {
        $created = HrSurveyInvitation::query()->insertOrIgnore([
            'survey_id' => $survey->id,
            'user_id' => $person->id,
            'about_user_id' => $about?->id,
            'send_key' => $key,
            'sent_on' => $today->toDateString(),
            'closes_on' => $closesOn->toDateString(),
            'answered' => false,
            'sent_by' => $actor?->id,
        ]);

        if ($created === 0) {
            return false;
        }

        $person->notify(new HrNotice(
            HrNotice::SURVEY_WAITING,
            'A survey is waiting for you: '.$survey->title,
            ($about ? 'About '.$about->name.'. ' : '').'Please answer by '.$closesOn->format('j M Y').'.'.($survey->is_anonymous ? ' Your answers are anonymous.' : ''),
            route('hr.surveys.index').'#waiting',
        ));

        return true;
    }
}
