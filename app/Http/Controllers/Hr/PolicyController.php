<?php

namespace App\Http\Controllers\Hr;

use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Policies\Audience;
use App\Hr\Policies\PolicyLibrary;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Document;
use App\Models\HrPolicy;
use App\Models\HrPolicyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Policies and handbooks. Everyone on staff reads the policies addressed to them and signs for themselves; adding,
 * replacing, archiving and reminding need Manage HR. A policy for the whole group is kept by group HR, one for a
 * company or country by HR covering it; HR of part of the group also follows the group's policies for its own people.
 */
class PolicyController extends Controller
{
    public function __construct(
        private readonly PolicyLibrary $library,
        private readonly Audience $audience,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $manages = $this->access->manages($user);
        $data = ['mine' => $this->library->forPerson($user), 'manages' => $manages];

        if ($manages) {
            $policies = $this->listed(HrPolicy::query(), $user)->with(['versions.document', 'department:id,name'])->orderByRaw('archived_at is not null')->orderBy('title')->get();
            $people = $this->access->managed($user);
            $data += [
                'policies' => $policies,
                'counts' => $this->library->signCounts($policies, $people),
                'keeps' => $policies->mapWithKeys(fn (HrPolicy $policy): array => [$policy->id => $this->library->manages($user, $policy)])->all(),
                'wholeGroup' => $people->isAll(),
                'choices' => $this->audience->choicesFor($user),
                'names' => $this->audience->choices(),
                'departments' => Department::query()->active()->orderBy('name')->get(['id', 'name']),
                'campaignPeople' => $this->library->peopleWaiting($people),
            ];
        }

        return view('hr.policies.index', $data);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate($this->rules(true), Audience::GRADE_MESSAGES);

        try {
            $this->library->assertAudience($input, $request->user());
            $policy = $this->library->add($input, $request->file('pdf'), $request->user());
        } catch (InvalidDocument|LeaveDenied $refused) {
            return $this->back('library')->with('hr_error', 'The policy was not added: '.$refused->getMessage())->withInput();
        }

        return $this->back('policy-'.$policy->id)->with('hr_status', $policy->title.' is in the library.');
    }

    public function update(Request $request, HrPolicy $policy): RedirectResponse
    {
        $this->authorizeKeeping($request, $policy);
        $input = $request->validate($this->rules(false), Audience::GRADE_MESSAGES);

        try {
            $this->library->assertAudience($input, $request->user());
            $this->library->change($policy, $input, $request->user(), $request->file('pdf'));
        } catch (InvalidDocument|LeaveDenied $refused) {
            return $this->back('policy-'.$policy->id)->with('hr_error', 'The policy was not changed: '.$refused->getMessage());
        }

        return $this->back('policy-'.$policy->id)->with('hr_status', $request->hasFile('pdf')
            ? 'Version '.$input['version_label'].' of '.$policy->title.' is now in force.'.($policy->requires_signature ? ' Everyone it is for signs it again.' : '')
            : $policy->title.' is saved.');
    }

    public function archive(Request $request, HrPolicy $policy): RedirectResponse
    {
        $this->authorizeKeeping($request, $policy);
        $archived = $request->boolean('archived', true);
        $this->library->archive($policy, $archived, $request->user());

        return $this->back('policy-'.$policy->id)->with('hr_status', $policy->title.($archived ? ' is archived. Nobody is asked to read or sign it any more.' : ' is back in the library.'));
    }

    /** The signed-in person accepts the version in force. There is no way to sign for anyone else. */
    public function sign(Request $request, HrPolicy $policy): RedirectResponse
    {
        $request->validate(['accept' => ['accepted']], ['accept.accepted' => 'Tick the box to say you have read and accept the policy.']);

        try {
            $this->library->sign($policy, $request->user(), $request->ip());
        } catch (LeaveDenied $denied) {
            return $this->back('waiting')->with('hr_error', $denied->getMessage());
        }

        return $this->back('mine')->with('hr_status', 'Thank you. Your acceptance of '.$policy->title.' is recorded.');
    }

    public function remind(Request $request, HrPolicy $policy): RedirectResponse
    {
        $this->authorizeListed($request, $policy);
        $told = $this->library->remind($policy, $request->user());

        return $this->back('policy-'.$policy->id)->with('hr_status', $told === 0
            ? 'Nobody is left to remind: everyone has signed '.$policy->title.'.'
            : $told.' '.($told === 1 ? 'person is' : 'people are').' reminded in the bell to sign '.$policy->title.'.');
    }

    public function campaign(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $told = $this->library->campaign($request->user());

        return $this->back('library')->with('hr_status', $told === 0
            ? 'Nobody is left to remind: every policy is signed.'
            : $told.' '.($told === 1 ? 'person is' : 'people are').' reminded in the bell about every policy they still have to sign.');
    }

    /** Who has signed one policy and who has not, among the people the HR person looks after, a page at a time. */
    public function people(Request $request, HrPolicy $policy): View
    {
        $this->authorizeListed($request, $policy);
        $people = $this->access->managed($request->user());

        return view('hr.policies.people', [
            'policy' => $policy->load('currentVersion'),
            'counts' => $this->library->signCounts(collect([$policy]), $people)[$policy->id] ?? null,
            'rows' => $this->library->signPage($policy, $people),
            'wholeGroup' => $people->isAll(),
        ]);
    }

    public function open(Request $request, HrPolicyVersion $version, DocumentStore $documents): StreamedResponse
    {
        return $documents->inline($this->document($version), $request->user());
    }

    public function download(Request $request, HrPolicyVersion $version, DocumentStore $documents): StreamedResponse
    {
        return $documents->download($this->document($version), $request->user());
    }

    private function document(HrPolicyVersion $version): Document
    {
        $document = $version->document;
        abort_if($document === null, 404);
        Gate::authorize('view-document', $document);

        return $document;
    }

    /**
     * The policies an HR person sees in the library: those they keep, and the group's own policies, whose signing
     * they follow for their people.
     *
     * @param  Builder<HrPolicy>  $policies
     * @return Builder<HrPolicy>
     */
    private function listed(Builder $policies, User $user): Builder
    {
        if ($this->access->managesGroup($user)) {
            return $policies;
        }

        return $policies->where(fn ($either) => $this->audience->constrainManaged($either, $user)
            ->orWhere(fn ($group) => $group->whereNull('company_id')->whereNull('country_code')));
    }

    private function authorizeKeeping(Request $request, HrPolicy $policy): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless($this->library->manages($request->user(), $policy), 403, 'This policy is kept by the HR people of another part of the group.');
    }

    private function authorizeListed(Request $request, HrPolicy $policy): void
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless($this->listed(HrPolicy::query(), $request->user())->whereKey($policy->id)->exists(), 403);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $new): array
    {
        $choices = $this->audience->choices();
        $withFile = $new ? 'required' : 'required_with:pdf';

        return [
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['nullable', 'string', 'max:500'],
            'category' => ['required', Rule::in(array_keys(HrPolicy::CATEGORIES))],
            'version_label' => [$withFile, 'nullable', 'string', 'max:40'],
            'effective_on' => [$withFile, 'nullable', 'date'],
            'important' => ['nullable', 'boolean'],
            'requires_signature' => ['nullable', 'boolean'],
            'resign_yearly' => ['nullable', 'boolean'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'country_code' => ['nullable', 'string', Rule::in($choices['countries'])],
            'company_id' => ['nullable', 'integer', Rule::in(array_keys($choices['companies']))],
            ...Audience::gradeRules($choices),
            'pdf' => [$new ? 'required' : 'nullable', 'file', 'mimes:pdf', 'max:'.(int) (PolicyLibrary::MAX_BYTES / 1024)],
        ];
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.policies.index').'#'.$anchor);
    }
}
