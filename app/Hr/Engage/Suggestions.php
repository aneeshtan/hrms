<?php

namespace App\Hr\Engage;

use App\Audit\AuditLogger;
use App\Hr\LeaveDesk;
use App\Models\HrSuggestion;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The anonymous suggestion box. A suggestion is stored with no person, no audit entry and only the date, so it can
 * never be linked to whoever wrote it. HR marks each one and may reply; a suggestion with a reply is shown to
 * everyone under "You said, we did".
 */
final class Suggestions
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function post(string $body): HrSuggestion
    {
        return HrSuggestion::query()->create(['body' => trim($body), 'posted_on' => LeaveDesk::today(), 'status' => 'new']);
    }

    public function update(HrSuggestion $suggestion, string $status, ?string $reply, User $actor): HrSuggestion
    {
        $reply = trim((string) $reply);

        $suggestion->update([
            'status' => $status,
            'reply' => $reply === '' ? null : $reply,
            'replied_by' => $actor->id,
            'replied_on' => LeaveDesk::today(),
        ]);

        $this->audit->record('hr_suggestion_updated', $actor, 'hr_suggestion', $suggestion->id, null, ['status' => $status, 'replied' => $reply !== '']);

        return $suggestion;
    }

    /** @return Collection<int, HrSuggestion> Every suggestion, newest first: for HR. */
    public function all(): Collection
    {
        return HrSuggestion::query()->orderByDesc('id')->limit(200)->get();
    }

    /** @return Collection<int, HrSuggestion> The suggestions HR has answered, for everyone. */
    public function answered(): Collection
    {
        return HrSuggestion::query()->whereNotNull('reply')->where('status', '!=', 'new')->orderByDesc('replied_on')->orderByDesc('id')->limit(50)->get();
    }
}
