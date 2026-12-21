<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Engage\Recognition;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Http\Controllers\Controller;
use App\Models\HrAnnouncement;
use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\HrThanks;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thank-you messages, company announcements and peer award nominations. Anyone on staff thanks or nominates any
 * colleague, found with the person picker. What is the whole group's (the company values, announcements to everyone
 * and the nomination windows) is kept by group HR; HR of a company or country hides thanks and decides nominations for
 * the people it looks after.
 */
class RecognitionController extends Controller
{
    public function __construct(
        private readonly Recognition $recognition,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $today = LeaveDesk::today();
        $user = $request->user();
        $manages = $this->access->manages($user);
        $group = $this->access->managesGroup($user);
        $windows = HrAwardWindow::query()->orderByDesc('opens_on')->limit(12)->get();

        return view('hr.engage.recognition', [
            'today' => $today,
            'manages' => $manages,
            'managesGroup' => $group,
            'values' => $this->recognition->values(),
            'thankedName' => old('to') ? User::query()->whereKey((int) old('to'))->value('name') : null,
            'nomineeName' => old('nominee') ? User::query()->whereKey((int) old('nominee'))->value('name') : null,
            'announcements' => $this->recognition->announcements($today),
            'thanks' => $this->recognition->thisWeek(),
            'monthCounts' => $this->recognition->monthCounts(),
            'windows' => $windows,
            'openWindows' => $windows->filter(fn (HrAwardWindow $window): bool => $window->isOpen($today))->values(),
            'suggestedWindow' => $this->recognition->suggestedWindow($today),
            'myNominations' => HrAwardNomination::query()->where('nominator_id', $user->id)->with('nominee:id,name', 'window')->orderByDesc('id')->limit(30)->get(),
            'winners' => HrAwardNomination::query()->where('status', HrAwardNomination::VALIDATED)->where('is_winner', true)->with('nominee:id,name', 'window')->orderByDesc('id')->limit(30)->get(),
            'nominations' => $manages
                ? $this->access->managed($user)->constrainByUser(HrAwardNomination::query(), 'nominee_id')->with('nominee:id,name', 'nominator:id,name', 'window')->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')->limit(200)->get()
                : collect(),
        ]);
    }

    public function thank(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'to' => ['required', 'integer'],
            'value' => ['required', 'string', 'max:60'],
            'message' => ['required', 'string', 'max:300'],
        ]);

        $colleague = Departments::staff(User::query())->findOrFail((int) $input['to']);

        try {
            $this->recognition->thank($request->user(), $colleague, $input['value'], $input['message']);
        } catch (LeaveDenied $denied) {
            return $this->back('thanks')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('thanks')->with('hr_status', 'Your thank-you is posted and '.$colleague->name.' is told.');
    }

    public function hideThanks(Request $request, HrThanks $thanks): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeAboutEither($request->user(), [$thanks->to_user_id, $thanks->from_user_id]);

        $this->recognition->hide($thanks, $request->user());

        return $this->back('thanks')->with('hr_status', 'The message is hidden.');
    }

    public function saveValues(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate(['values' => ['required', 'string', 'max:1000']]);

        try {
            $this->recognition->saveValues(preg_split('/\R/', $input['values']) ?: [], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('values')->with('hr_error', $denied->getMessage());
        }

        return $this->back('values')->with('hr_status', 'The company values are saved.');
    }

    public function announce(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:5000'],
            'is_pinned' => ['nullable', 'boolean'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:'.LeaveDesk::today()->toDateString()],
        ]);

        $this->recognition->announce($input, $request->user());

        return $this->back('announcements')->with('hr_status', 'The announcement is posted and everyone is told in the bell.');
    }

    public function removeAnnouncement(Request $request, HrAnnouncement $announcement): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $this->recognition->removeAnnouncement($announcement, $request->user());

        return $this->back('announcements')->with('hr_status', 'The announcement is removed.');
    }

    public function openWindow(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());

        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'opens_on' => ['required', 'date'],
            'closes_on' => ['required', 'date'],
        ]);

        try {
            $window = $this->recognition->openWindow($input['name'], CarbonImmutable::parse($input['opens_on'], 'UTC'), CarbonImmutable::parse($input['closes_on'], 'UTC'), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('awards')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('awards')->with('hr_status', $window->name.' takes nominations from '.$window->period().'.');
    }

    public function nominate(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'window' => ['required', 'integer'],
            'nominee' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $window = HrAwardWindow::query()->findOrFail((int) $input['window']);
        $nominee = Departments::staff(User::query())->findOrFail((int) $input['nominee']);

        try {
            $this->recognition->nominate($window, $request->user(), $nominee, $input['reason']);
        } catch (LeaveDenied $denied) {
            return $this->back('awards')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('awards')->with('hr_status', 'Your nomination of '.$nominee->name.' is with HR.');
    }

    public function decide(Request $request, HrAwardNomination $nomination): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->authorizeAboutEither($request->user(), [$nomination->nominee_id]);

        $input = $request->validate(['action' => ['required', Rule::in(['validate', 'reject', 'winner', 'not_winner'])]]);

        try {
            $this->recognition->decide($nomination, $input['action'], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('nominations')->with('hr_error', $denied->getMessage());
        }

        return $this->back('nominations')->with('hr_status', match ($input['action']) {
            'validate' => 'The nomination is validated.',
            'reject' => 'The nomination is rejected.',
            'winner' => 'Marked as a winner. The certificate can be downloaded.',
            default => 'No longer marked as a winner.',
        });
    }

    public function certificate(Request $request, HrAwardNomination $nomination): Response
    {
        abort_unless($this->recognition->canDownload($request->user(), $nomination), 403);

        $nomination->load('nominee:id,name', 'window');

        return response($this->recognition->certificate($nomination), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="certificate-'.Str::slug($nomination->nominee?->name ?? 'winner').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * HR of part of the group acts only on what concerns the people it looks after.
     *
     * @param  list<int|null>  $userIds
     */
    private function authorizeAboutEither(User $actor, array $userIds): void
    {
        if ($this->access->managesGroup($actor)) {
            return;
        }

        $people = $this->access->managed($actor);

        foreach (User::query()->whereIn('id', array_filter($userIds))->with('employeeProfile')->get() as $person) {
            if ($people->covers($person)) {
                return;
            }
        }

        abort(403);
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.recognition.index').'#'.$anchor);
    }
}
