<?php

namespace App\Hr\Engage;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\WorkingCalendar;
use App\Models\HrAnnouncement;
use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\HrThanks;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Recognition between colleagues: thank-you messages under a company value, HR's announcements, and peer award
 * nominations inside a window HR opens. A winner HR marks gets a certificate; no money is involved anywhere.
 */
final class Recognition
{
    public const VALUES_SETTING = 'hr_recognition_values';

    public const DEFAULT_VALUES = ['Teamwork', 'Customer first', 'Ownership', 'Going the extra mile'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SettingsStore $settings,
    ) {}

    /** @return list<string> The company values a thank-you is given under. */
    public function values(): array
    {
        $saved = array_values(array_filter(array_map(
            fn (mixed $value): string => trim((string) $value),
            (array) $this->settings->get(self::VALUES_SETTING, []),
        )));

        return $saved === [] ? self::DEFAULT_VALUES : $saved;
    }

    /** @param  list<string>  $values */
    public function saveValues(array $values, User $actor): void
    {
        $values = array_values(array_unique(array_filter(array_map(fn (string $value): string => Str::limit(trim($value), 60, ''), $values))));

        if ($values === []) {
            throw new LeaveDenied('Keep at least one company value.');
        }

        $this->settings->set(self::VALUES_SETTING, $values, $actor);
    }

    public function thank(User $from, User $to, string $value, string $message): HrThanks
    {
        if ($from->id === $to->id) {
            throw new LeaveDenied('A thank-you is for a colleague, not for yourself.');
        }

        if (! in_array($value, $this->values(), true)) {
            throw new LeaveDenied('Pick one of the company values.');
        }

        $thanks = HrThanks::query()->create(['from_user_id' => $from->id, 'to_user_id' => $to->id, 'value' => $value, 'message' => trim($message)]);

        $this->audit->record('hr_thanks_sent', $from, 'hr_thanks', $thanks->id, null, ['to_user_id' => $to->id, 'value' => $value]);
        $to->notify(new HrNotice(HrNotice::THANKED, $from->name.' thanked you: '.$value, $thanks->message, route('hr.recognition.index').'#thanks'));

        return $thanks;
    }

    public function hide(HrThanks $thanks, User $actor): void
    {
        $thanks->update(['hidden_at' => now(), 'hidden_by' => $actor->id]);
        $this->audit->record('hr_thanks_hidden', $actor, 'hr_thanks', $thanks->id, null, ['from_user_id' => $thanks->from_user_id, 'to_user_id' => $thanks->to_user_id]);
    }

    /**
     * This week's thank-yous (the office week starts on Monday), newest first.
     *
     * @return Collection<int, HrThanks>
     */
    public function thisWeek(): Collection
    {
        return HrThanks::query()
            ->whereNull('hidden_at')
            ->where('created_at', '>=', $this->officeNow()->startOfWeek()->utc())
            ->with('from:id,name', 'to:id,name')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * How many thank-yous each person received this month, most first.
     *
     * @return Collection<int, array{name: string, total: int}>
     */
    public function monthCounts(): Collection
    {
        $totals = HrThanks::query()
            ->whereNull('hidden_at')
            ->where('created_at', '>=', $this->officeNow()->startOfMonth()->utc())
            ->selectRaw('to_user_id, count(*) as total')
            ->groupBy('to_user_id')
            ->pluck('total', 'to_user_id');

        $names = User::query()->whereIn('id', $totals->keys())->pluck('name', 'id');

        return $totals
            ->map(fn (mixed $total, int $id): array => ['name' => (string) ($names[$id] ?? 'Former colleague'), 'total' => (int) $total])
            ->sortBy([['total', 'desc'], ['name', 'asc']])
            ->values();
    }

    /**
     * @param  array{title: string, body: string, is_pinned?: bool, expires_on?: string|null}  $input
     */
    public function announce(array $input, User $actor): HrAnnouncement
    {
        $announcement = HrAnnouncement::query()->create([
            'title' => $input['title'],
            'body' => trim($input['body']),
            'is_pinned' => (bool) ($input['is_pinned'] ?? false),
            'expires_on' => $input['expires_on'] ?? null,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_announcement_posted', $actor, 'hr_announcement', $announcement->id, null, ['title' => $announcement->title]);

        Notification::send(
            Departments::staff(User::query())->where('id', '!=', $actor->id)->get(),
            new HrNotice(HrNotice::ANNOUNCEMENT, $announcement->title, Str::limit($announcement->body, 160), route('hr.recognition.index').'#announcements'),
        );

        return $announcement;
    }

    public function removeAnnouncement(HrAnnouncement $announcement, User $actor): void
    {
        $announcement->delete();
        $this->audit->record('hr_announcement_removed', $actor, 'hr_announcement', $announcement->id, ['title' => $announcement->title]);
    }

    /**
     * The announcements not yet expired, pinned ones first.
     *
     * @return Collection<int, HrAnnouncement>
     */
    public function announcements(CarbonImmutable $today): Collection
    {
        return HrAnnouncement::query()
            ->where(fn ($q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', $today->toDateString()))
            ->with('author:id,name')
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->limit(30)
            ->get();
    }

    public function openWindow(string $name, CarbonImmutable $opensOn, CarbonImmutable $closesOn, User $actor): HrAwardWindow
    {
        if ($closesOn->lt($opensOn)) {
            throw new LeaveDenied('The window closes on or after the day it opens.');
        }

        $window = HrAwardWindow::query()->create(['name' => $name, 'opens_on' => $opensOn, 'closes_on' => $closesOn, 'created_by' => $actor->id]);
        $this->audit->record('hr_award_window_opened', $actor, 'hr_award_window', $window->id, null, ['name' => $name, 'opens_on' => $opensOn->toDateString(), 'closes_on' => $closesOn->toDateString()]);

        return $window;
    }

    /**
     * The dates suggested for a new window: 1 to 31 August, this year or next when August has passed.
     *
     * @return array{opens_on: string, closes_on: string}
     */
    public function suggestedWindow(CarbonImmutable $today): array
    {
        $year = $today->month > 8 ? $today->year + 1 : $today->year;

        return ['opens_on' => $year.'-08-01', 'closes_on' => $year.'-08-31'];
    }

    public function nominate(HrAwardWindow $window, User $nominator, User $nominee, string $reason): HrAwardNomination
    {
        if (! $window->isOpen(LeaveDesk::today())) {
            throw new LeaveDenied('Nominations for '.$window->name.' are open from '.$window->period().' only.');
        }

        if ($nominator->id === $nominee->id) {
            throw new LeaveDenied('You cannot nominate yourself.');
        }

        if ($window->nominations()->where('nominator_id', $nominator->id)->where('nominee_id', $nominee->id)->exists()) {
            throw new LeaveDenied('You have already nominated '.$nominee->name.' for '.$window->name.'.');
        }

        $nomination = $window->nominations()->create([
            'nominator_id' => $nominator->id,
            'nominee_id' => $nominee->id,
            'reason' => trim($reason),
            'status' => HrAwardNomination::PENDING,
        ]);

        $this->audit->record('hr_award_nominated', $nominator, 'hr_award_nomination', $nomination->id, null, ['nominee_id' => $nominee->id, 'window_id' => $window->id]);

        return $nomination;
    }

    /**
     * HR validates or rejects a nomination, or marks a validated one as a winner (or takes that back).
     *
     * @param  'validate'|'reject'|'winner'|'not_winner'  $action
     */
    public function decide(HrAwardNomination $nomination, string $action, User $actor): HrAwardNomination
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR decides nominations.');
        }

        if (in_array($actor->id, [$nomination->nominee_id, $nomination->nominator_id], true)) {
            throw new LeaveDenied('Someone else in HR, or an administrator, decides a nomination you made or received.');
        }

        if (in_array($action, ['winner', 'not_winner'], true)) {
            if ($nomination->status !== HrAwardNomination::VALIDATED) {
                throw new LeaveDenied('Validate the nomination before marking a winner.');
            }

            $nomination->update(['is_winner' => $action === 'winner']);
        } else {
            $nomination->update([
                'status' => $action === 'validate' ? HrAwardNomination::VALIDATED : HrAwardNomination::REJECTED,
                'is_winner' => $action === 'validate' ? $nomination->is_winner : false,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);
        }

        $this->audit->record('hr_award_nomination_'.$action, $actor, 'hr_award_nomination', $nomination->id, null, ['nominee_id' => $nomination->nominee_id, 'status' => $nomination->status, 'winner' => $nomination->is_winner]);

        return $nomination;
    }

    /** The winner downloads their own certificate; HR downloads any. */
    public function canDownload(User $actor, HrAwardNomination $nomination): bool
    {
        return $nomination->hasCertificate() && ($nomination->nominee_id === $actor->id || $this->access->manages($actor));
    }

    public function certificate(HrAwardNomination $nomination): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.engage.certificate', [
            'nomination' => $nomination,
            'organization' => app(Branding::class)->organisationName(),
        ])->render());
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function officeNow(): CarbonImmutable
    {
        return CarbonImmutable::now(WorkingCalendar::TIMEZONE);
    }
}
