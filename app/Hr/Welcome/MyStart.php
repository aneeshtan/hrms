<?php

namespace App\Hr\Welcome;

use App\Hr\DocumentKind;
use App\Hr\LeaveDesk;
use App\Hr\Movements\ChangeRequests;
use App\Hr\Policies\PolicyLibrary;
use App\Models\EmployeeTask;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\HrDocumentSubmission;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * "Getting started": what a person still owes their own record, one step at a time. Nothing is kept for it: every
 * step is read from the record itself, so it is done the moment the detail, document, signature or course is. A step
 * is "waiting" when the person has done their part and HR or their manager has to check it.
 */
final class MyStart
{
    public const DONE = 'done';

    public const WAITING = 'waiting';

    public const OPEN = 'open';

    /** The personal details asked for, with how each reads in a sentence. */
    private const PERSONAL = ['date_of_birth' => 'date of birth', 'nationality' => 'nationality', 'gender' => 'gender', 'marital_status' => 'marital status'];

    public function __construct(
        private readonly ChangeRequests $changes,
        private readonly PolicyLibrary $policies,
    ) {}

    /**
     * @return Collection<string, array{key: string, number: int, title: string, why: string, state: string, lines: list<array{text: string, state: string}>, action: string|null, url: string|null, form: string|null}>
     */
    public function steps(User $person): Collection
    {
        $person->loadMissing('employeeProfile.company');
        $steps = [
            $this->contact($person),
            $this->personal($person),
            $this->bank($person),
            $this->documents($person),
            $this->policiesStep($person),
            $this->courses($person),
            $this->tasks($person),
        ];

        return collect($steps)->values()->map(fn (array $step, int $at): array => ['number' => $at + 1] + $step)->keyBy('key');
    }

    /**
     * The first step the person still has to act on.
     *
     * @param  Collection<string, array<string, mixed>>  $steps
     * @return array<string, mixed>|null
     */
    public function next(Collection $steps): ?array
    {
        return $steps->firstWhere('state', self::OPEN);
    }

    /** How many steps still need the person. */
    public function openCount(User $person): int
    {
        return $this->steps($person)->where('state', self::OPEN)->count();
    }

    /** The document kinds this person must have on file. @return list<DocumentKind> */
    public function requiredDocuments(User $person): array
    {
        $profile = $person->employeeProfile;
        $country = strtolower(trim((string) $profile?->company?->country));
        $inUae = $country === '' || in_array($country, ['ae', 'are', 'uae', 'united arab emirates'], true);
        $nationality = strtolower((string) $profile?->nationality);
        $citizen = $inUae && (str_contains($nationality, 'emirati') || in_array($nationality, ['uae', 'united arab emirates'], true));

        return array_values(array_filter([
            DocumentKind::Passport,
            $citizen ? null : DocumentKind::Visa,
            $inUae ? DocumentKind::EmiratesId : null,
        ]));
    }

    /** @return array<string, mixed> */
    private function contact(User $person): array
    {
        $profile = $person->employeeProfile;
        $lines = [
            $this->line('Personal phone', filled($profile?->personal_phone)),
            $this->line('Emergency contact, with a name and a phone number', filled($profile?->emergency_contact)),
        ];

        return $this->step('contact', 'Add your phone and emergency contact', 'So HR can reach you, or someone close to you, if something happens at work. Only you and HR see these.', $lines, null, null, 'contact');
    }

    /** @return array<string, mixed> */
    private function personal(User $person): array
    {
        $profile = $person->employeeProfile;
        $asked = $this->changes->waitingOf($person)->where('kind', 'personal')->isNotEmpty();
        $lines = [];

        foreach (self::PERSONAL as $field => $label) {
            $lines[] = $this->line(ucfirst($label), filled($profile?->{$field}), $asked);
        }

        return $this->step('personal', 'Complete your personal details', 'These go on your letters, your visa paperwork and your medical insurance. You send them once and they are saved after a check.', $lines, 'Fill in my details', route('hr.people.file', $person).'#change-requests');
    }

    /** @return array<string, mixed> */
    private function bank(User $person): array
    {
        $profile = $person->employeeProfile;
        $asked = $this->changes->waitingOf($person)->where('kind', 'bank')->isNotEmpty();
        $lines = [
            $this->line('Bank name', filled($profile?->bank_name), $asked),
            $this->line('IBAN or account number', filled($profile?->bank_account), $asked),
        ];

        return $this->step('bank', 'Give the bank account for your salary', 'Your salary is paid into this account. It is saved after a check, so a typing mistake cannot send your pay elsewhere.', $lines, 'Add my bank details', route('hr.people.file', $person).'#change-requests');
    }

    /** @return array<string, mixed> */
    private function documents(User $person): array
    {
        $today = LeaveDesk::today();
        $onFile = $person->employeeDocuments()->get()->keyBy(fn ($document): string => $document->kind->value);
        $sent = HrDocumentSubmission::query()->where('user_id', $person->id)->where('status', HrDocumentSubmission::WAITING)->pluck('kind')->map(fn ($kind): string => $kind instanceof DocumentKind ? $kind->value : (string) $kind)->all();
        $lines = [];

        foreach ($this->requiredDocuments($person) as $kind) {
            $document = $onFile[$kind->value] ?? null;
            $expired = $document !== null && $document->stage($today) === 'expired';
            $waiting = in_array($kind->value, $sent, true);
            $lines[] = [
                'text' => $kind->label().match (true) {
                    $waiting => ': sent, HR is checking it',
                    $expired => ': expired on '.$document->expires_on->format('j M Y').', send the renewed one',
                    $document !== null && $document->expires_on !== null => ': on file, expires '.$document->expires_on->format('j M Y'),
                    $document !== null => ': on file',
                    default => ': not on file yet',
                },
                'state' => $waiting ? self::WAITING : ($document !== null && ! $expired ? self::DONE : self::OPEN),
            ];
        }

        return $this->step('documents', 'Send your identity documents', 'The company must hold a valid copy of each. Send a scan or a clear photo with its expiry date; HR checks it before it goes on your file.', $lines, null, null, 'document');
    }

    /** @return array<string, mixed> */
    private function policiesStep(User $person): array
    {
        $waiting = array_values($this->policies->waitingFor(collect([$person]))[$person->id] ?? []);
        $lines = $waiting === []
            ? [$this->line('No policy is waiting for your signature', true)]
            : array_map(fn (array $row): array => $this->line($row['policy']->title, false), $waiting);

        return $this->step('policies', 'Read and sign the company policies', 'Signing says you have read a policy. Each takes a few minutes.', $lines, 'Read and sign', route('hr.policies.index').'#waiting');
    }

    /** @return array<string, mixed> */
    private function courses(User $person): array
    {
        $courses = HrCourseEnrolment::query()->where('user_id', $person->id)
            ->whereHas('course', fn ($courses) => $courses->where('status', HrCourse::PUBLISHED))
            ->with('course:id,title')->orderByDesc('id')->get()->unique('hr_course_id')->values();
        $lines = $courses->isEmpty()
            ? [$this->line('No course has been given to you', true)]
            : $courses->map(fn (HrCourseEnrolment $course): array => $this->line($course->course->title.($course->due_on !== null && ! $course->isDone() ? ', due '.$course->due_on->format('j M Y') : ''), $course->isDone()))->all();

        return $this->step('courses', 'Finish the courses given to you', 'Short courses on how the company works and what is expected of everyone.', $lines, 'Open my learning', route('hr.learning.index'));
    }

    /** @return array<string, mixed> */
    private function tasks(User $person): array
    {
        $tasks = EmployeeTask::query()->where('assignee_id', $person->id)->where('user_id', $person->id)->orderBy('due_on')->orderBy('sort_order')->get();
        $lines = $tasks->isEmpty()
            ? [$this->line('HR has not given you any other step', true)]
            : $tasks->map(fn (EmployeeTask $task): array => $this->line($task->title.($task->due_on !== null && $task->done_at === null ? ', due '.$task->due_on->format('j M Y') : ''), $task->done_at !== null))->all();

        return $this->step('tasks', 'Do the steps HR gave you', 'The things on your joining checklist that only you can do.', $lines, 'Open my steps', route('hr.index').'#tasks');
    }

    /**
     * @param  list<array{text: string, state: string}>  $lines
     * @return array<string, mixed>
     */
    private function step(string $key, string $title, string $why, array $lines, ?string $action, ?string $url, ?string $form = null): array
    {
        $states = array_column($lines, 'state');
        $state = in_array(self::OPEN, $states, true) ? self::OPEN : (in_array(self::WAITING, $states, true) ? self::WAITING : self::DONE);

        return compact('key', 'title', 'why', 'state', 'lines', 'action', 'url', 'form');
    }

    /** @return array{text: string, state: string} */
    private function line(string $text, bool $done, bool $waiting = false): array
    {
        return ['text' => $text, 'state' => $done ? self::DONE : ($waiting ? self::WAITING : self::OPEN)];
    }
}
