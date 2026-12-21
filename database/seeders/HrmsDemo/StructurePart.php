<?php

namespace Database\Seeders\HrmsDemo;

use App\Models\EmployeeProfile;
use App\Models\HrAsset;
use App\Models\HrPosition;
use App\Models\HrProbationReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Positions, company assets and probation decisions. At the head office (MGT) and the holding company the largest
 * roles of each department become budgeted positions, most with a seat or two still vacant and one frozen, and the
 * people in those roles fill them. Everyone at those two offices holds a laptop, managers a phone too, with a few in
 * stock, one lost, and one laptop still held by a leaver so "Held by leavers" has something to show. Two recent joiners
 * of the head office reach the end of their probation in the coming weeks: one waits for their manager's
 * recommendation, the other's recommendation waits for HR.
 */
final class StructurePart
{
    /** @var list<string> */
    public array $skipped = [];

    /** @var list<string> The offices that keep positions and assets in the demo. */
    private const OFFICES = ['MGT', 'HOLD'];

    /** How many positions each department of an office gets at most. */
    private const POSITIONS_PER_DEPARTMENT = 3;

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $offices = array_values(array_filter(array_map(fn (string $code): ?int => $this->demo->codes[$code] ?? null, self::OFFICES)));

        if ($offices === []) {
            $this->skipped[] = 'Positions and assets: no MGT or HOLD in the demo group.';

            return;
        }

        foreach ($offices as $officeId) {
            $this->positions($officeId);
        }

        $this->assets($offices);
        $this->probations($this->demo->codes['MGT'] ?? $offices[0]);
    }

    /** The largest roles of each department of an office, as positions with their holders and a few vacant seats. */
    private function positions(int $officeId): void
    {
        $demo = $this->demo;
        $roles = [];

        foreach ($demo->active([$officeId]) as $person) {
            if ($person['level'] === 'ceo') {
                continue;
            }

            $roles[$person['dept']][$person['designation']][] = $person;
        }

        $frozen = false;

        foreach ($roles as $department => $designations) {
            uasort($designations, fn (array $a, array $b): int => count($b) <=> count($a));

            foreach (array_slice($designations, 0, self::POSITIONS_PER_DEPARTMENT, true) as $title => $holders) {
                $vacant = $demo->chance(0.6) ? $demo->rand(1, 2) : 0;
                $status = ! $frozen && $vacant > 0 && count($holders) === 1 ? HrPosition::FROZEN : HrPosition::OPEN;
                $frozen = $frozen || $status === HrPosition::FROZEN;
                $positionId = $demo->insertGetId('hr_positions', $demo->row(HrPosition::class, [
                    'title' => $title,
                    'company_id' => $officeId,
                    'department_id' => $demo->departments[$department] ?? null,
                    'grade_id' => $demo->grades[$holders[0]['grade']] ?? null,
                    'headcount' => count($holders) + $vacant,
                    'status' => $status,
                    'starts_on' => $demo->today->subYears(2)->startOfYear()->toDateString(),
                    'created_by' => $demo->personas['chief'],
                ], $demo->at($demo->today->subYears(2)->startOfYear(), 9)));

                EmployeeProfile::query()->whereIn('user_id', array_column($holders, 'id'))->update(['position_id' => $positionId]);
            }
        }
    }

    /**
     * Laptops for everyone at the offices, phones for managers, some spares, one lost phone, and a laptop still out
     * with someone who has left.
     *
     * @param  list<int>  $offices
     */
    private function assets(array $offices): void
    {
        $demo = $this->demo;
        $numbers = [];
        $hr = $demo->personas['chief'];

        $add = function (int $companyId, string $kind, string $prefix, string $description, float $value, ?int $holderId, string $status, ?CarbonImmutable $issued, ?string $note = null) use ($demo, &$numbers, $hr): void {
            $numbers[$companyId][$prefix] = ($numbers[$companyId][$prefix] ?? 0) + 1;
            $bought = $issued ?? $demo->today->subMonths($demo->rand(2, 20));
            $condition = $status === HrAsset::IN_STOCK ? 'new' : $demo->pick(['new', 'good', 'good', 'fair']);
            $assetId = $demo->insertGetId('hr_assets', $demo->row(HrAsset::class, [
                'company_id' => $companyId,
                'kind' => $kind,
                'tag' => $prefix.'-'.str_pad((string) $numbers[$companyId][$prefix], 4, '0', STR_PAD_LEFT),
                'serial' => strtoupper($demo->code(10)),
                'description' => $description,
                'value' => $value,
                'currency' => 'USD',
                'status' => $status,
                'holder_id' => $status === HrAsset::ISSUED ? $holderId : null,
                'issued_on' => $status === HrAsset::ISSUED ? $issued?->toDateString() : null,
                'condition' => $condition,
                'created_by' => $hr,
            ], $demo->at($bought, 9)));
            $events = [['asset_id' => $assetId, 'event' => 'added', 'user_id' => null, 'happened_on' => $bought->toDateString(), 'condition' => 'new', 'note' => null, 'actor_id' => $hr, 'created_at' => $demo->at($bought, 9)]];

            if ($issued !== null && $holderId !== null) {
                $events[] = ['asset_id' => $assetId, 'event' => 'issued', 'user_id' => $holderId, 'happened_on' => $issued->toDateString(), 'condition' => $condition, 'note' => null, 'actor_id' => $hr, 'created_at' => $demo->at($issued, 10)];
            }

            if ($status === HrAsset::LOST) {
                $events[] = ['asset_id' => $assetId, 'event' => 'lost', 'user_id' => $holderId, 'happened_on' => $demo->today->subDays(12)->toDateString(), 'condition' => null, 'note' => $note, 'actor_id' => $hr, 'created_at' => $demo->at($demo->today->subDays(12), 11)];
            }

            $demo->insert('hr_asset_events', $events);
        };

        foreach ($offices as $officeId) {
            foreach ($demo->active([$officeId]) as $person) {
                $issued = $person['joined']->greaterThan($demo->today->subYears(3)) ? $person['joined'] : $demo->today->subMonths($demo->rand(3, 30));
                $add($officeId, 'Laptop', 'LT', $demo->pick(['Dell Latitude 5440', 'Lenovo ThinkPad T14', 'HP EliteBook 840', 'MacBook Air 13']), (float) $demo->rand(900, 1600), $person['id'], HrAsset::ISSUED, $issued);

                if (in_array($person['level'], ['manager', 'head', 'exec', 'country', 'ceo'], true) || $demo->chance(0.15)) {
                    $add($officeId, 'Phone', 'PH', $demo->pick(['iPhone 15', 'Samsung Galaxy S24', 'Google Pixel 8']), (float) $demo->rand(600, 1100), $person['id'], HrAsset::ISSUED, $issued);
                }
            }

            foreach (range(1, 3) as $spare) {
                $add($officeId, 'Laptop', 'LT', 'Dell Latitude 5440 (spare)', 1100.0, null, HrAsset::IN_STOCK, null);
            }
        }

        $head = $offices[0];
        $staff = array_values($demo->active([$head]));

        if ($staff !== []) {
            $loser = $demo->pick($staff);
            $add($head, 'Phone', 'PH', 'Samsung Galaxy A55', 420.0, $loser['id'], HrAsset::LOST, $demo->today->subMonths(8), 'Reported lost in a taxi');
        }

        $leavers = array_values(array_filter($demo->people, fn (array $person): bool => ! $person['active'] && $person['unit'] === $head && $person['left'] !== null));

        if ($leavers === []) {
            $this->skipped[] = 'Assets: no leaver at the head office to hold a laptop.';

            return;
        }

        usort($leavers, fn (array $a, array $b): int => $b['left'] <=> $a['left']);
        $add($head, 'Laptop', 'LT', 'Lenovo ThinkPad T14', 1250.0, $leavers[0]['id'], HrAsset::ISSUED, $leavers[0]['joined']->greaterThan($demo->today->subYears(3)) ? $leavers[0]['joined'] : $demo->today->subYears(2));
        $add($head, 'Access card', 'AC', 'Head office access card', 15.0, $leavers[0]['id'], HrAsset::ISSUED, $demo->today->subYears(1));
    }

    /**
     * Two recent joiners whose probation ends in the coming weeks, of the head office where there are two: one waiting
     * for the manager, one whose manager recommended confirming and waits for HR. Their probation is brought forward
     * to the coming weeks, never past six months from joining.
     */
    private function probations(int $headId): void
    {
        $demo = $this->demo;
        $managerPersona = $demo->personas['manager'] ?? 0;
        $recentJoiners = fn (?array $units): array => array_values(array_filter(
            $demo->active($units),
            fn (array $person): bool => $person['persona'] === null && $person['manager'] !== null && $person['level'] !== 'ceo'
                && $person['joined']->greaterThan($demo->today->subMonths(6)),
        ));
        $recent = $recentJoiners($demo->withBranches($headId));

        if (count($recent) < 2) {
            $recent = $recentJoiners(null);
        }

        usort($recent, fn (array $a, array $b): int => [$b['manager'] === $managerPersona, $a['joined']] <=> [$a['manager'] === $managerPersona, $b['joined']]);
        $chosen = array_slice($recent, 0, 2);

        if (count($chosen) < 2) {
            $this->skipped[] = 'Probation: fewer than two recent joiners to show probations ending.';

            return;
        }

        foreach ([[9, null], [16, HrProbationReview::CONFIRM]] as $index => [$days, $recommendation]) {
            $person = $chosen[$index];
            $endsOn = $demo->today->addDays($days);
            $endsOn = $endsOn->min($person['joined']->addMonthsNoOverflow(6));
            EmployeeProfile::query()->where('user_id', $person['id'])->update([
                'probation_ends_on' => $endsOn->toDateString(),
                'probation_outcome' => null,
                'probation_alerted_on' => $demo->today->subDays(2)->toDateString(),
            ]);

            DB::table('hr_probation_reviews')->insert($demo->row(HrProbationReview::class, [
                'user_id' => $person['id'],
                'ends_on' => $endsOn->toDateString(),
                'status' => $recommendation === null ? HrProbationReview::WAITING_MANAGER : HrProbationReview::WAITING_HR,
                'recommendation' => $recommendation,
                'reason' => $recommendation === null ? null : 'Settled in well and met the goals set for the probation.',
                'recommended_by' => $recommendation === null ? null : $person['manager'],
                'recommended_at' => $recommendation === null ? null : $demo->at($demo->today->subDay(), 15),
            ], $demo->at($demo->today->subDays(2), 7)));
        }
    }
}
