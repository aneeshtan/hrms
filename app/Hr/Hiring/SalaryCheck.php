<?php

namespace App\Hr\Hiring;

use App\Hr\Rewards\SalaryRanges;
use App\Models\HrCompany;
use App\Models\HrGrade;

/**
 * Where a monthly amount sits against the approved salary range of a company and grade: inside, below the minimum or
 * above the maximum. Until salary ranges are set up there is nothing to check against, and nothing is blocked.
 */
class SalaryCheck
{
    /**
     * @return array{status: string, text: string, range: array{currency: string, min: float, mid: float, max: float}|null}
     */
    public function check(?HrCompany $company, ?HrGrade $grade, ?float $monthly, string $currency): array
    {
        $range = $this->rangeFor($company, $grade);

        if ($range === null) {
            return ['status' => 'none', 'text' => 'No salary range set up yet', 'range' => null];
        }

        $span = $range['currency'].' '.number_format($range['min'], 2).' to '.number_format($range['max'], 2);

        if ($monthly === null) {
            return ['status' => 'none', 'text' => 'No amount to check. The range is '.$span.'.', 'range' => $range];
        }

        if (strtoupper($currency) !== strtoupper($range['currency'])) {
            return ['status' => 'none', 'text' => 'The range is in '.$range['currency'].', so an amount in '.strtoupper($currency).' is not compared. The range is '.$span.'.', 'range' => $range];
        }

        return match (true) {
            $monthly > $range['max'] => ['status' => 'above', 'text' => 'Above the maximum of the range ('.$span.')', 'range' => $range],
            $monthly < $range['min'] => ['status' => 'below', 'text' => 'Below the minimum of the range ('.$span.')', 'range' => $range],
            default => ['status' => 'inside', 'text' => 'Inside the range ('.$span.')', 'range' => $range],
        };
    }

    /** @return array{currency: string, min: float, mid: float, max: float}|null */
    protected function rangeFor(?HrCompany $company, ?HrGrade $grade): ?array
    {
        if (! class_exists(SalaryRanges::class)) {
            return null;
        }

        $range = app(SalaryRanges::class)->rangeFor($company, $grade);

        if (! is_array($range)) {
            return null;
        }

        return [
            'currency' => strtoupper((string) ($range['currency'] ?? 'USD')),
            'min' => (float) ($range['min'] ?? 0),
            'mid' => (float) ($range['mid'] ?? 0),
            'max' => (float) ($range['max'] ?? 0),
        ];
    }
}
