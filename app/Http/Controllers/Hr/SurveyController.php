<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\Engage\Suggestions;
use App\Hr\Engage\Surveys;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Policies\Audience;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrSuggestion;
use App\Models\HrSurvey;
use App\Models\HrSurveyInvitation;
use App\Models\HrSurveyQuestion;
use App\Models\HrSurveyResponse;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Staff surveys and the suggestion box: HR defines, sends and reads results; a person answers what they were sent. */
class SurveyController extends Controller
{
    /** How many question rows the "new survey" form offers. */
    public const QUESTION_ROWS = 8;

    public function __construct(
        private readonly Surveys $surveys,
        private readonly Suggestions $suggestions,
        private readonly HrAccess $access,
        private readonly Audience $audience,
    ) {}

    /**
     * Surveys and the suggestion box. HR sees the surveys it keeps: group HR the group's, HR of a company or country
     * the ones made for it. The suggestion box is anonymous and carries no company, so only group HR reads it, and
     * the exit themes, drawn from the whole group, are group HR's too.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $today = LeaveDesk::today();
        $manages = $this->access->manages($user);
        $group = $this->access->managesGroup($user);

        return view('hr.engage.surveys', [
            'today' => $today,
            'manages' => $manages,
            'managesGroup' => $group,
            'waiting' => $this->surveys->waitingFor($user, $today),
            'answered' => $this->suggestions->answered(),
            'surveys' => $manages
                ? $this->audience->constrainManaged(HrSurvey::query(), $user)->withCount(['questions', 'invitations', 'invitations as answered_count' => fn ($q) => $q->where('answered', true)])->orderBy('id')->get()
                : collect(),
            'suggestions' => $group ? $this->suggestions->all() : collect(),
            'exitThemes' => $group ? $this->surveys->exitThemes($today) : [],
            'staff' => $manages ? $this->access->managed($user)->constrainUsers(Departments::staff(User::query()))->orderBy('name')->get(['id', 'name']) : collect(),
            'departments' => $manages ? Department::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'name']) : collect(),
            'choices' => $manages ? $this->audience->choicesFor($user) : ['companies' => [], 'grades' => [], 'countries' => []],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:1000'],
            'kind' => ['required', Rule::in(array_keys(HrSurvey::KINDS))],
            'is_anonymous' => ['nullable', 'boolean'],
            'send_day' => ['nullable', 'integer', Rule::in([30, 90])],
            'questions' => ['required', 'array', 'max:'.self::QUESTION_ROWS],
            'questions.*.label' => ['nullable', 'string', 'max:300'],
            'questions.*.type' => ['nullable', Rule::in(array_keys(HrSurveyQuestion::TYPES))],
            'questions.*.options' => ['nullable', 'string', 'max:600'],
            'questions.*.is_required' => ['nullable', 'boolean'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'country_code' => ['nullable', 'string', 'alpha', 'max:3'],
            'company_id' => ['nullable', 'integer', Rule::exists('hr_companies', 'id')],
        ]);

        if (in_array($input['kind'], Surveys::AUTOMATIC_KINDS, true) && ! $this->access->managesGroup($request->user())) {
            return $this->back('new-survey')->with('hr_error', 'Onboarding and exit surveys are sent by themselves across the group, so only HR for the whole group makes them.')->withInput();
        }

        if (! $this->audience->managesAudience($request->user(), $input['country_code'] ?? null, $input['company_id'] ?? null)) {
            return $this->back('new-survey')->with('hr_error', 'Choose a company or country you look after as who the survey is for: only HR for the whole group surveys everyone.')->withInput();
        }

        $questions = [];

        foreach ($input['questions'] as $row) {
            $label = trim((string) ($row['label'] ?? ''));

            if ($label === '') {
                continue;
            }

            $questions[] = [
                'type' => $row['type'] ?? HrSurveyQuestion::RATING,
                'label' => $label,
                'options' => array_values(array_unique(array_filter(array_map(fn (string $option): string => mb_substr(trim($option), 0, 100), explode(',', (string) ($row['options'] ?? '')))))),
                'is_required' => (bool) ($row['is_required'] ?? false),
            ];
        }

        try {
            $survey = $this->surveys->create($input, $questions, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('new-survey')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('surveys')->with('hr_status', '"'.$survey->title.'" is saved. Send it when you are ready.');
    }

    public function defaults(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        try {
            $made = $this->surveys->createDefaults($request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('surveys')->with('hr_error', $denied->getMessage());
        }

        return $this->back('surveys')->with('hr_status', $made.' built-in surveys are added. The onboarding and exit ones are sent by themselves each morning.');
    }

    public function destroy(Request $request, HrSurvey $survey): RedirectResponse
    {
        $this->authorizeSurvey($request, $survey);

        try {
            $this->surveys->delete($survey, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('surveys')->with('hr_error', $denied->getMessage());
        }

        return $this->back('surveys')->with('hr_status', 'The survey is removed.');
    }

    public function send(Request $request, HrSurvey $survey): RedirectResponse
    {
        $this->authorizeSurvey($request, $survey);

        $input = $request->validate([
            'audience' => ['required', Rule::in(['all', 'department', 'people'])],
            'department_id' => ['nullable', 'integer', 'required_if:audience,department'],
            'people' => ['nullable', 'array', 'required_if:audience,people'],
            'people.*' => ['integer'],
            'closes_on' => ['required', 'date'],
        ], ['people.required_if' => 'Choose at least one person.', 'department_id.required_if' => 'Choose a department.']);

        $people = $this->audience->constrainToAudience($this->access->managed($request->user())->constrainUsers(Departments::staff(User::query())), $survey)
            ->when($input['audience'] === 'department', fn ($q) => $q->where('department_id', (int) $input['department_id']))
            ->when($input['audience'] === 'people', fn ($q) => $q->whereIn('id', $input['people'] ?? []))
            ->get();

        try {
            $sent = $this->surveys->send($survey, $people, CarbonImmutable::parse($input['closes_on'], 'UTC'), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('surveys')->with('hr_error', $denied->getMessage());
        }

        return $this->back('surveys')->with('hr_status', $sent === 0
            ? 'Nobody new was sent "'.$survey->title.'": everyone chosen already has it from today.'
            : '"'.$survey->title.'" is sent to '.$sent.' '.($sent === 1 ? 'person' : 'people').'. They are told in the bell.');
    }

    public function results(Request $request, HrSurvey $survey): View
    {
        $this->authorizeSurvey($request, $survey);

        $survey->load('questions');

        return view('hr.engage.results', [
            'survey' => $survey,
            'results' => $this->surveys->results($survey),
            'responses' => $survey->is_anonymous
                ? collect()
                : $this->managedResponses($request->user(), $survey)->with('invitation.user:id,name', 'invitation.about:id,name')->orderByDesc('id')->get(),
        ]);
    }

    /** One person's answers to a survey that is not anonymous. Each look is written to the audit log. */
    public function response(Request $request, HrSurvey $survey, HrSurveyResponse $response, AuditLogger $audit): View
    {
        $this->authorizeSurvey($request, $survey);
        abort_if($survey->is_anonymous || $response->survey_id !== $survey->id || $response->invitation_id === null, 404);
        abort_unless($this->managedResponses($request->user(), $survey)->whereKey($response->id)->exists(), 404);

        $response->load('answers', 'invitation.user:id,name', 'invitation.about:id,name');
        $survey->load('questions');

        $audit->record('hr_survey_response_viewed', $request->user(), 'hr_survey_response', $response->id, null, ['survey_id' => $survey->id, 'user_id' => $response->invitation?->user_id]);

        return view('hr.engage.response', [
            'survey' => $survey,
            'response' => $response,
            'answers' => $response->answers->keyBy('question_id'),
        ]);
    }

    public function answer(Request $request, HrSurveyInvitation $invitation): View|RedirectResponse
    {
        abort_unless($invitation->user_id === $request->user()->id, 403);

        if (! $invitation->isOpen(LeaveDesk::today())) {
            return $this->back('waiting')->with('hr_error', $invitation->answered ? 'You have already answered this survey. Answers cannot be changed.' : 'This survey has closed.');
        }

        $invitation->load('survey.questions', 'about:id,name');

        return view('hr.engage.answer', ['invitation' => $invitation, 'survey' => $invitation->survey]);
    }

    public function submit(Request $request, HrSurveyInvitation $invitation): RedirectResponse
    {
        abort_unless($invitation->user_id === $request->user()->id, 403);

        $input = $request->validate(['answers' => ['nullable', 'array'], 'answers.*' => ['nullable', 'string', 'max:2000']]);
        $invitation->load('survey.questions');

        try {
            $this->surveys->answer($invitation, $input['answers'] ?? [], $request->user());
        } catch (LeaveDenied $denied) {
            return $invitation->answered
                ? $this->back('waiting')->with('hr_error', $denied->getMessage())
                : redirect()->route('hr.surveys.answer', $invitation)->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('waiting')->with('hr_status', 'Thank you. Your answers are saved'.($invitation->survey->is_anonymous ? ' without your name.' : '.'));
    }

    /** Anyone on staff posts to the suggestion box. Nothing about the sender is kept. */
    public function suggest(Request $request): RedirectResponse
    {
        $input = $request->validate(['body' => ['required', 'string', 'min:5', 'max:2000']]);

        $this->suggestions->post($input['body']);

        return $this->back('suggest')->with('hr_status', 'Thank you. Your suggestion is with HR, without your name.');
    }

    public function updateSuggestion(Request $request, HrSuggestion $suggestion): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'status' => ['required', Rule::in(['noted', 'in_progress', 'done'])],
            'reply' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->suggestions->update($suggestion, $input['status'], $input['reply'] ?? null, $request->user());

        return $this->back('suggestions')->with('hr_status', 'The suggestion is marked '.lcfirst($suggestion->statusLabel()).'.');
    }

    /** Only the HR people who keep a survey send it, remove it and read its results. */
    private function authorizeSurvey(Request $request, HrSurvey $survey): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless($this->audience->manages($request->user(), $survey), 403, 'This survey is kept by the HR people of another part of the group.');
    }

    /**
     * The named responses of a survey this HR person may open: every one for HR for the whole group, otherwise only
     * those from the people they look after.
     *
     * @return HasMany<HrSurveyResponse, HrSurvey>
     */
    private function managedResponses(User $actor, HrSurvey $survey): HasMany
    {
        $responses = $survey->responses();

        if (! $this->access->managesGroup($actor)) {
            $responses->whereIn('invitation_id', $this->access->managed($actor)->constrainByUser(HrSurveyInvitation::query()->select('id')));
        }

        return $responses;
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.surveys.index').'#'.$anchor);
    }
}
