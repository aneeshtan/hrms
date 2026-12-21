<?php

namespace App\Hr\Hiring;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\MalwareScanner;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrInterview;
use App\Models\HrInterviewEvaluation;
use App\Models\HrRequisition;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Candidates and their way through a requisition: HR records a candidate with their CV, puts them forward for an
 * approved requisition, moves the application from stage to stage (each move is kept), and schedules interviews.
 * Each interviewer fills in their own evaluation. An application becomes "hired" only through the hand-off to
 * onboarding. HR acts only on the requisitions of the companies they look after, and on the candidates they reach
 * (HiringAccess::managesCandidate).
 */
final class Pipeline
{
    public const MAX_INTERVIEWERS = 6;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly HiringAccess $hiring,
    ) {}

    /**
     * @param  array{name: string, email: string, phone?: string|null, source: string, referred_by?: int|string|null}  $input
     */
    public function addCandidate(array $input, ?UploadedFile $cv, User $actor): HrCandidate
    {
        $this->assertHr($actor);

        $referrer = ($input['referred_by'] ?? null) ? (int) $input['referred_by'] : null;

        if ($input['source'] === 'referral' && $referrer === null) {
            throw new LeaveDenied('Choose the colleague who referred the candidate.');
        }

        return DB::transaction(function () use ($input, $cv, $actor, $referrer): HrCandidate {
            $candidate = HrCandidate::query()->create([
                'name' => trim($input['name']),
                'email' => mb_strtolower(trim($input['email'])),
                'phone' => ($input['phone'] ?? '') === '' ? null : $input['phone'],
                'source' => $input['source'],
                'referred_by' => $input['source'] === 'referral' ? $referrer : null,
                'created_by' => $actor->id,
            ]);

            if ($cv !== null) {
                $this->storeCv($candidate, $cv, $actor);
            }

            $this->audit->record('hr_candidate_added', $actor, 'hr_candidate', $candidate->id, null, [
                'source' => $candidate->source,
                'referred_by' => $candidate->referred_by,
                'cv' => $cv !== null,
            ]);

            return $candidate;
        });
    }

    public function attachCv(HrCandidate $candidate, UploadedFile $cv, User $actor): void
    {
        $this->assertHr($actor);
        $this->hiring->authorizeCandidate($actor, $candidate);
        $this->storeCv($candidate, $cv, $actor);
        $this->audit->record('hr_candidate_cv_added', $actor, 'hr_candidate', $candidate->id);
    }

    /** Puts a candidate forward for an approved requisition. */
    public function apply(HrCandidate $candidate, HrRequisition $requisition, User $actor): HrApplication
    {
        $this->assertHr($actor);
        $this->hiring->authorizeRequisition($actor, $requisition);
        $this->hiring->authorizeCandidate($actor, $candidate);

        if (! $requisition->isOpen()) {
            throw new LeaveDenied('Candidates are added only to an approved, open requisition.');
        }

        if ($candidate->applications()->where('requisition_id', $requisition->id)->exists()) {
            throw new LeaveDenied($candidate->name.' is already a candidate for this requisition.');
        }

        return DB::transaction(function () use ($candidate, $requisition, $actor): HrApplication {
            $application = HrApplication::query()->create([
                'candidate_id' => $candidate->id,
                'requisition_id' => $requisition->id,
                'stage' => 'new',
                'stage_changed_at' => now(),
                'created_by' => $actor->id,
            ]);
            $application->stages()->create(['from_stage' => null, 'to_stage' => 'new', 'changed_by' => $actor->id]);
            $this->audit->record('hr_application_added', $actor, 'hr_application', $application->id, null, ['candidate_id' => $candidate->id, 'requisition_id' => $requisition->id]);

            return $application;
        });
    }

    /** HR moves an application to another stage. "Hired" is reached only by starting onboarding. */
    public function moveStage(HrApplication $application, string $stage, ?string $note, User $actor): HrApplication
    {
        $this->assertHrFor($actor, $application);

        if (! array_key_exists($stage, HrApplication::STAGES) || $stage === 'hired') {
            throw new LeaveDenied('An application becomes hired when onboarding is started from an accepted offer.');
        }

        if ($application->isFinal()) {
            throw new LeaveDenied('This application is already '.lcfirst($application->stageLabel()).'.');
        }

        if ($application->stage === $stage) {
            throw new LeaveDenied('The application is already at '.lcfirst($application->stageLabel()).'.');
        }

        $this->record($application, $stage, $note, $actor);

        return $application;
    }

    /** Writes a stage move and its history line. Callers check the move is allowed. */
    public function record(HrApplication $application, string $stage, ?string $note, User $actor): void
    {
        $from = $application->stage;
        $application->update(['stage' => $stage, 'stage_changed_at' => now()]);
        $application->stages()->create(['from_stage' => $from, 'to_stage' => $stage, 'note' => $note, 'changed_by' => $actor->id]);
        $this->audit->record('hr_application_stage_changed', $actor, 'hr_application', $application->id, ['stage' => $from], ['stage' => $stage]);
    }

    /**
     * Schedules an interview with its panel; each interviewer is told in the bell. An application still at new or
     * screening moves to interview.
     *
     * @param  array{scheduled_at: string, mode: string, location?: string|null}  $input
     * @param  list<int>  $interviewerIds
     */
    public function schedule(HrApplication $application, array $input, array $interviewerIds, User $actor): HrInterview
    {
        $this->assertHrFor($actor, $application);

        if ($application->isFinal()) {
            throw new LeaveDenied('This application is already '.lcfirst($application->stageLabel()).'.');
        }

        $interviewers = User::query()->whereKey(array_unique($interviewerIds))->where('is_active', true)->get();

        if ($interviewers->isEmpty()) {
            throw new LeaveDenied('Choose at least one interviewer.');
        }

        $interview = DB::transaction(function () use ($application, $input, $interviewers, $actor): HrInterview {
            $interview = $application->interviews()->create([
                'scheduled_at' => $input['scheduled_at'],
                'mode' => $input['mode'],
                'location' => ($input['location'] ?? '') === '' ? null : $input['location'],
                'created_by' => $actor->id,
            ]);

            foreach ($interviewers as $interviewer) {
                $interview->evaluations()->create(['user_id' => $interviewer->id]);
            }

            if (in_array($application->stage, ['new', 'screening'], true)) {
                $this->record($application, 'interview', null, $actor);
            }

            $this->audit->record('hr_interview_scheduled', $actor, 'hr_application', $application->id, null, [
                'interview_id' => $interview->id,
                'scheduled_at' => $interview->scheduled_at->toDateTimeString(),
                'interviewers' => $interviewers->pluck('id')->all(),
            ]);

            return $interview;
        });

        $title = $application->requisition?->title ?? 'a vacancy';

        foreach ($interviewers->reject(fn (User $user): bool => $user->id === $actor->id) as $interviewer) {
            $interviewer->notify(new HrNotice(
                HrNotice::INTERVIEW_ASSIGNED,
                'Interview for '.$title,
                $interview->modeLabel().' interview on '.$interview->scheduled_at->format('j M Y, H:i').'. Fill in your evaluation afterwards.',
                route('hr.hiring.applications.show', $application),
            ));
        }

        return $interview;
    }

    /**
     * An interviewer fills in, or corrects, their own evaluation: a rating from 1 to 5 for each criterion of the
     * requisition, a recommendation and comments.
     *
     * @param  array<string, int|string>  $ratings  By criterion.
     */
    public function evaluate(HrInterview $interview, array $ratings, string $recommendation, ?string $comments, User $actor): HrInterviewEvaluation
    {
        $evaluation = $interview->evaluations()->where('user_id', $actor->id)->first();

        if ($evaluation === null) {
            throw new LeaveDenied('Only the interviewers on this interview fill in its evaluation.');
        }

        if (! array_key_exists($recommendation, HrInterviewEvaluation::RECOMMENDATIONS)) {
            throw new LeaveDenied('Choose a recommendation.');
        }

        $criteria = $interview->application?->requisition?->criteriaList() ?? [];
        $clean = [];

        foreach ($criteria as $criterion) {
            $rating = (int) ($ratings[$criterion] ?? 0);

            if ($rating < 1 || $rating > 5) {
                throw new LeaveDenied('Rate every criterion from 1 to 5.');
            }

            $clean[$criterion] = $rating;
        }

        $evaluation->update([
            'ratings' => $clean,
            'recommendation' => $recommendation,
            'comments' => ($comments ?? '') === '' ? null : $comments,
            'submitted_at' => now(),
        ]);

        $this->audit->record('hr_interview_evaluated', $actor, 'hr_application', $interview->application_id, null, [
            'interview_id' => $interview->id,
            'recommendation' => $recommendation,
        ]);

        return $evaluation;
    }

    /**
     * The average of every rating given in the submitted evaluations of these interviews, or null when none.
     *
     * @param  Collection<int, HrInterview>  $interviews  With their evaluations loaded.
     */
    public function averageScore(Collection $interviews): ?float
    {
        $ratings = $interviews
            ->flatMap(fn (HrInterview $interview): Collection => $interview->evaluations)
            ->filter(fn (HrInterviewEvaluation $evaluation): bool => $evaluation->submitted_at !== null)
            ->flatMap(fn (HrInterviewEvaluation $evaluation): array => array_values(array_map('intval', (array) $evaluation->ratings)));

        return $ratings->isEmpty() ? null : round($ratings->avg(), 2);
    }

    private function storeCv(HrCandidate $candidate, UploadedFile $cv, User $actor): void
    {
        $this->scanner->assertClean((string) $cv->getRealPath());
        $this->store->storeUpload($cv, 'hr_candidate', $candidate, $actor);
    }

    private function assertHr(User $actor): void
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR does this.');
        }
    }

    /** Only the HR people who look after the application's requisition act on it. */
    private function assertHrFor(User $actor, HrApplication $application): void
    {
        $this->assertHr($actor);
        $this->hiring->authorizeRequisition($actor, $application->requisition()->firstOrFail());
    }
}
