<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\Org\Pay;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Payslips. A person sees their own payslip of a run once the run is paid (marked sent or locked) and its payslips
 * are released, and never anyone else's. HR who works with the pay of every company the run pays opens any payslip of
 * it, also before it is released, which is noted in the audit log.
 */
final class Payslips
{
    public function __construct(
        private readonly PayrollRuns $runs,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The person's released payslips, newest first.
     *
     * @return Collection<int, HrPayrollRunLine>
     */
    public function of(User $person): Collection
    {
        return HrPayrollRunLine::query()
            ->where('user_id', $person->id)
            ->whereNotNull('calculation')
            ->whereHas('run', fn ($run) => $run->whereNotNull('payslips_released_at')->whereIn('status', [HrPayrollRun::SENT, HrPayrollRun::LOCKED]))
            ->with('run.company:id,name')
            ->get()
            ->sortByDesc(fn (HrPayrollRunLine $line): string => sprintf('%04d%02d%03d', $line->run->year, $line->run->month, $line->run->off_cycle_no))
            ->values();
    }

    /** Whether the line's payslip is released to its person. */
    public static function isReleased(HrPayrollRunLine $line): bool
    {
        return $line->calculation !== null && $line->run?->payslips_released_at !== null && $line->run->isFinal();
    }

    /**
     * Refuses unless the line is the person's own released payslip, or the person is HR who works with the run's pay.
     *
     * @throws AuthorizationException
     */
    public function authorizeView(HrPayrollRunLine $line, User $actor): void
    {
        $line->loadMissing('run.company');

        if ($line->user_id === $actor->id && self::isReleased($line)) {
            return;
        }

        if (! Gate::forUser($actor)->allows(HrAccess::PERMISSION)) {
            throw new AuthorizationException($line->user_id === $actor->id ? 'This payslip is not ready yet.' : 'A payslip is seen only by its person and HR who works with their pay.');
        }

        $this->runs->authorizeRun($line->run, $actor);

        if ($line->user_id !== $actor->id) {
            $this->audit->record(Pay::VIEWED, $actor, 'user', $line->user_id, null, null, ['shown' => ['payslip'], 'run_id' => $line->run_id]);
        }
    }

    /**
     * Totals of the calendar year up to and including this payslip: from the person's released payslips of the year
     * before it (by month, then off-cycle number), and this one.
     *
     * @return array{gross: string, deductions: string, net: string, currency: string}
     */
    public function yearToDate(HrPayrollRunLine $line): array
    {
        $run = $line->run;
        $key = fn (HrPayrollRun $other): int => $other->month * 1000 + $other->off_cycle_no;
        $earlier = HrPayrollRunLine::query()
            ->where('user_id', $line->user_id)
            ->whereKeyNot($line->id)
            ->where('currency', $line->currency)
            ->whereNotNull('calculation')
            ->whereHas('run', fn ($other) => $other->where('year', $run->year)->where('month', '<=', $run->month)->whereNotNull('payslips_released_at')->whereIn('status', [HrPayrollRun::SENT, HrPayrollRun::LOCKED]))
            ->with('run:id,year,month,off_cycle_no')
            ->get()
            ->filter(fn (HrPayrollRunLine $other): bool => $key($other->run) < $key($run));

        $totals = ['gross' => 0, 'deductions' => 0, 'net' => 0];

        foreach ([...$earlier->all(), $line] as $each) {
            $result = $each->calculationResult() ?? [];
            $totals['gross'] += GrossToNet::cents($result['gross'] ?? 0);
            $totals['deductions'] += GrossToNet::cents($result['total_deductions'] ?? 0);
            $totals['net'] += GrossToNet::cents($result['net'] ?? 0);
        }

        return [
            'gross' => GrossToNet::money($totals['gross']),
            'deductions' => GrossToNet::money($totals['deductions']),
            'net' => GrossToNet::money($totals['net']),
            'currency' => $line->currency,
        ];
    }
}
