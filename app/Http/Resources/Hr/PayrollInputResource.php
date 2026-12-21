<?php

namespace App\Http\Resources\Hr;

use App\Models\HrPayrollRunLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One person's line of a checked payroll run, as the payroll provider's file has it: the pay parts in the line's
 * currency, days paid and unpaid, overtime hours and the extras. Only for a client holding read:payroll-inputs. The
 * working steps HR sees are not sent.
 *
 * @property HrPayrollRunLine $resource
 */
final class PayrollInputResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $line = $this->resource;
        $money = fn (?string $value): ?string => $value === null ? null : number_format((float) $value, 2, '.', '');

        return [
            'person_id' => $line->user_id,
            'employee_no' => $line->employee_no,
            'name' => $line->user?->name,
            'cost_centre' => $line->costCentre?->code,
            'currency' => $line->currency,
            'basic' => $money($line->basic),
            'housing' => $money($line->housing),
            'transport' => $money($line->transport),
            'other' => $money($line->other),
            'gross' => $money($line->gross),
            'days_in_month' => $line->days_in_month,
            'days_paid' => (float) $line->days_paid,
            'unpaid_days' => (float) $line->unpaid_days,
            'overtime_hours' => $line->overtime_hours === null ? null : (float) $line->overtime_hours,
            'expenses' => $money($line->expenses),
            'bonus' => $money($line->bonus),
            'settlement' => $money($line->settlement),
            'one_offs' => array_map(fn (array $item): array => ['label' => (string) ($item['label'] ?? ''), 'amount' => number_format((float) ($item['amount'] ?? 0), 2, '.', '')], $line->oneOffItems()),
        ];
    }
}
