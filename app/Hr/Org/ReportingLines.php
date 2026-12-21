<?php

namespace App\Hr\Org;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Team\TeamActionDenied;

/**
 * Who a person reports to. A person cannot report to themselves, to someone disabled, or to someone who already reports
 * to them, directly or further down.
 */
final class ReportingLines
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Sets the manager a person reports to, or none.
     *
     * @throws TeamActionDenied
     */
    public function setReportsTo(User $member, ?User $manager, User $actor): void
    {
        if ($manager !== null) {
            if ($manager->id === $member->id) {
                throw new TeamActionDenied('A person cannot report to themselves.');
            }

            if (! $manager->is_active) {
                throw new TeamActionDenied("{$manager->name} is disabled, so nobody can report to them.");
            }

            $seen = [];
            $current = $manager;
            while ($current->reports_to_id !== null && ! isset($seen[$current->id])) {
                $seen[$current->id] = true;
                if ((int) $current->reports_to_id === $member->id) {
                    throw new TeamActionDenied("{$manager->name} already reports to {$member->name}, so {$member->name} cannot report to them.");
                }
                $current = User::query()->find($current->reports_to_id);
                if ($current === null) {
                    break;
                }
            }
        }

        $before = $member->reports_to_id === null ? null : (int) $member->reports_to_id;
        $member->forceFill(['reports_to_id' => $manager?->id])->save();

        $this->audit->record('reports_to_changed', $actor, 'user', $member->id, ['reports_to_id' => $before], ['reports_to_id' => $manager?->id]);
    }
}
