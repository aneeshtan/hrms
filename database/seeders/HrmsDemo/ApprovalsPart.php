<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Approvals\ApprovalSettings;
use App\Hr\Approvals\Delegations;
use App\Models\User;

/**
 * Approvals as HR left them: Meridian Gulf Trading sends leave of more than five working days to the department head
 * after the line manager, and reminds a manager after two working days and escalates to the department head after
 * four. The manager persona is away this week and named her own manager to decide for her. Each is saved through the
 * service people use, as the person who would.
 */
final class ApprovalsPart
{
    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $demo = $this->demo;
        $chief = $demo->persona('chief');
        $settings = app(ApprovalSettings::class);
        $trading = $demo->codes['MGT'] ?? null;

        if ($trading !== null) {
            $settings->save($trading, ApprovalSettings::LEAVE, ['steps' => [
                ['type' => ApprovalSettings::LINE_MANAGER],
                ['type' => ApprovalSettings::DEPARTMENT_HEAD, 'over_days' => 5],
            ]], $chief);
            $settings->save($trading, ApprovalSettings::ESCALATION, ['remind_after' => 2, 'escalate_after' => 4, 'target' => ApprovalSettings::DEPARTMENT_HEAD], $chief);
        }

        $manager = $demo->persona('manager');
        $delegateId = $demo->people[$manager->id]['manager'] ?? $demo->personas['company'];
        $delegate = User::query()->whereKey($delegateId)->where('is_active', true)->first();

        if ($delegate !== null && $delegate->id !== $manager->id) {
            app(Delegations::class)->name($manager, $delegate->id, $demo->today->subDays(2)->toDateString(), $demo->today->addDays(5)->toDateString(), 'Annual leave', $manager);
        }
    }
}
