<?php

namespace App\Hr\Movements;

use App\Models\Department;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\HrPosition;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * A person's career history, read from the movements applied to their file: what changed and when, in names rather
 * than ids, and where they stood in the organisation on any past date.
 */
final class History
{
    public function __construct(private readonly Movements $movements) {}

    /**
     * The person's organisation fields as they were on a date: today's values with every movement that took effect
     * after that date undone, latest applied first.
     *
     * @return array{company_id: int|null, grade_id: int|null, cost_centre_id: int|null, designation: string|null, employment_type: string|null, dotted_line_id: int|null, hr_partner_id: int|null, department_id: int|null, reports_to_id: int|null, position_id: int|null}
     */
    public function asAt(User $person, CarbonInterface $date): array
    {
        $facts = $this->movements->current($person);
        $later = EmployeeMovement::query()
            ->where('user_id', $person->id)
            ->where('status', EmployeeMovement::APPLIED)
            ->whereDate('effective_on', '>', $date->toDateString())
            ->orderByDesc('applied_at')
            ->orderByDesc('id')
            ->get(['id', 'changes']);

        foreach ($later as $movement) {
            foreach ($movement->changes ?? [] as $field => $change) {
                if (array_key_exists($field, $facts)) {
                    $facts[$field] = $change['from'] ?? null;
                }
            }
        }

        return $facts;
    }

    /**
     * The applied movements of a person, newest first, with each change in readable labels. Pay is included only
     * when asked for: the caller decides that with Pay::canSee.
     *
     * @return list<array{movement: EmployeeMovement, lines: list<array{label: string, from: string, to: string}>, pay: array<string, string>|null}>
     */
    public function timeline(User $person, bool $withPay): array
    {
        $movements = EmployeeMovement::query()
            ->where('user_id', $person->id)
            ->where('status', EmployeeMovement::APPLIED)
            ->with(['maker:id,name', 'decider:id,name'])
            ->orderByDesc('effective_on')
            ->orderByDesc('applied_at')
            ->orderByDesc('id')
            ->get();

        return $this->describe($movements, $withPay);
    }

    /**
     * Movements with their changes in readable labels.
     *
     * @param  Collection<int, EmployeeMovement>  $movements
     * @return list<array{movement: EmployeeMovement, lines: list<array{label: string, from: string, to: string}>, pay: array<string, string>|null}>
     */
    public function describe(Collection $movements, bool $withPay): array
    {
        $names = $this->names($movements);
        $rows = [];

        foreach ($movements as $movement) {
            $lines = [];

            foreach ($movement->changes ?? [] as $field => $change) {
                $lines[] = [
                    'label' => Movements::FIELD_LABELS[$field] ?? $field,
                    'from' => $this->shown($field, $change['from'] ?? null, $names),
                    'to' => $field === 'employee_no' && ($change['to'] ?? null) === null ? 'A new number' : $this->shown($field, $change['to'] ?? null, $names),
                ];
            }

            $rows[] = ['movement' => $movement, 'lines' => $lines, 'pay' => $withPay ? $movement->pay() : null];
        }

        return $rows;
    }

    /**
     * The names behind every id the movements mention, read once.
     *
     * @param  Collection<int, EmployeeMovement>  $movements
     * @return array<string, Collection<int, string>>
     */
    private function names(Collection $movements): array
    {
        $ids = [];

        foreach ($movements as $movement) {
            foreach ($movement->changes ?? [] as $field => $change) {
                foreach (['from', 'to'] as $side) {
                    if (is_int($change[$side] ?? null)) {
                        $ids[$field][] = $change[$side];
                    }
                }
            }
        }

        $people = array_merge($ids['reports_to_id'] ?? [], $ids['dotted_line_id'] ?? [], $ids['hr_partner_id'] ?? []);

        return [
            'company' => HrCompany::query()->whereIn('id', $ids['company_id'] ?? [])->pluck('name', 'id'),
            'grade' => HrGrade::query()->whereIn('id', $ids['grade_id'] ?? [])->get(['id', 'code', 'name'])->mapWithKeys(fn (HrGrade $grade): array => [$grade->id => $grade->code.' · '.$grade->name]),
            'cost_centre' => HrCostCentre::query()->whereIn('id', $ids['cost_centre_id'] ?? [])->get(['id', 'code', 'name'])->mapWithKeys(fn (HrCostCentre $centre): array => [$centre->id => $centre->code.' · '.$centre->name]),
            'department' => Department::query()->whereIn('id', $ids['department_id'] ?? [])->pluck('name', 'id'),
            'person' => User::query()->whereIn('id', $people)->pluck('name', 'id'),
            'position' => HrPosition::query()->whereIn('id', $ids['position_id'] ?? [])->pluck('title', 'id'),
        ];
    }

    /**
     * @param  array<string, Collection<int, string>>  $names
     */
    private function shown(string $field, mixed $value, array $names): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $list = match ($field) {
            'company_id' => 'company',
            'grade_id' => 'grade',
            'cost_centre_id' => 'cost_centre',
            'department_id' => 'department',
            'position_id' => 'position',
            'reports_to_id', 'dotted_line_id', 'hr_partner_id' => 'person',
            default => null,
        };

        if ($list !== null) {
            return $names[$list][(int) $value] ?? 'No longer on record';
        }

        return match ($field) {
            'employment_type' => EmployeeProfile::EMPLOYMENT_TYPES[$value] ?? (string) $value,
            'exit_type' => EmployeeProfile::EXIT_TYPES[$value] ?? (string) $value,
            'joined_on', 'left_on', 'resigned_on' => CarbonImmutable::parse((string) $value)->format('j M Y'),
            'rehire_eligible' => $value ? 'Yes' : 'No',
            'is_active' => $value ? 'Active' : 'Disabled',
            default => (string) $value,
        };
    }

    /** A pay change as one line, e.g. "$4,500.00 a month: basic $3,500.00, housing $1,000.00". */
    public static function payLine(array $pay): string
    {
        $currency = (string) ($pay['currency'] ?? 'USD');
        $money = fn (float $amount): string => ($currency === 'USD' ? '$' : $currency.' ').number_format($amount, 2);
        $parts = [];
        $total = 0.0;

        foreach (EmployeePay::PARTS as $part => $label) {
            $amount = (float) ($pay[$part] ?? 0);
            $total += $amount;

            if ($amount > 0) {
                $parts[] = lcfirst($label).' '.$money($amount);
            }
        }

        return $money($total).' a month'.($parts === [] ? '' : ': '.implode(', ', $parts));
    }
}
