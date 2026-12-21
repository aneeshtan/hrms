<?php

namespace App\Hr\Helpdesk;

use App\Hr\HrAccess;
use App\Models\HrRequest;
use Illuminate\Http\Request;

/** What the HR requests page shows a person: the form, their own requests, and for the people who handle them the queue. */
final class RequestsOverview
{
    public function __construct(
        private readonly RequestDesk $desk,
        private readonly RequestCategories $categories,
        private readonly ServiceClock $clock,
        private readonly HrAccess $access,
    ) {}

    /** @return array<string, mixed> */
    public function for(Request $request): array
    {
        $user = $request->user();
        $handles = $this->desk->queuesOf($user) !== [];
        $filters = [
            'status' => (string) $request->query('status', ''),
            'category' => (string) $request->query('category', ''),
            'assigned' => (string) $request->query('assigned', ''),
            'late' => $request->boolean('late'),
        ];

        return [
            'categories' => $this->categories->all(),
            'mine' => HrRequest::query()->where('user_id', $user->id)->with('assignee:id,name')->latest()->latest('id')->limit(100)->get(),
            'handles' => $handles,
            'queue' => $handles ? $this->desk->queue($user, $filters) : null,
            'summary' => $handles ? $this->desk->monthSummary($user) : null,
            'filters' => $filters,
            'managesHr' => $this->access->manages($user),
            'managesGroup' => $this->access->managesGroup($user),
            'clock' => $this->clock,
            'now' => now(),
        ];
    }
}
