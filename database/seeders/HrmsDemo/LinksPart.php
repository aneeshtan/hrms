<?php

namespace Database\Seeders\HrmsDemo;

use App\Models\HrLink;
use App\Models\HrLinkAttendance;
use App\Models\HrLinkFigure;
use App\Models\HrLinkLeave;
use App\Models\HrLinkLeaveBalance;
use App\Models\HrLinkOrgUnit;
use App\Models\HrLinkPerson;
use App\Models\HrLinkSyncLog;
use App\Models\HrLinkTransfer;
use Illuminate\Support\Str;

/**
 * Linked installs: this install as the head office of two sample subsidiaries on example.com addresses, each sharing
 * its organisation, figures, directory and leave and attendance (not pay), with a sync log, twelve months of figures,
 * a few dozen people and one transfer waiting to be accepted. Their secrets are random and never shown, and the demo
 * never calls them (App\Hr\Links\LinkClient refuses inside it).
 */
final class LinksPart
{
    /** @var list<string> */
    public array $skipped = [];

    private const SUBSIDIARIES = [
        ['name' => 'SAMPLE Levant Subsidiary', 'url' => 'https://levant-hr.example.com', 'country' => 'JO', 'city' => 'Amman', 'currency' => 'JOD', 'people' => 22, 'headcount' => 140],
        ['name' => 'SAMPLE Asia Subsidiary', 'url' => 'https://asia-hr.example.com', 'country' => 'SG', 'city' => 'Singapore', 'currency' => 'SGD', 'people' => 16, 'headcount' => 85],
    ];

    private const FIRST = ['Lina', 'Omar', 'Rania', 'Karim', 'Dima', 'Tarek', 'Nour', 'Ziad', 'Mei', 'Arjun', 'Wei', 'Priya', 'Hana', 'Daniel', 'Sara', 'Yusuf'];

    private const LAST = ['Haddad', 'Khoury', 'Nassar', 'Saleh', 'Tan', 'Lim', 'Rao', 'Chen', 'Darwish', 'Farah', 'Ong', 'Iyer'];

    private const TITLES = ['Accountant', 'Planner', 'Sales executive', 'HR officer', 'Analyst', 'Engineer', 'Coordinator', 'Team lead'];

    private const DEPARTMENTS = ['Finance', 'Operations', 'Sales', 'People'];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $chief = $this->demo->persona('chief');
        $now = $this->demo->today->setTime(9, 0);

        foreach (self::SUBSIDIARIES as $index => $subsidiary) {
            $link = new HrLink([
                'link_key' => Str::lower(Str::random(40)),
                'side' => HrLink::HEAD_OFFICE,
                'remote_name' => $subsidiary['name'],
                'remote_url' => $subsidiary['url'],
                'remote_install_id' => Str::lower(Str::random(32)),
                'created_by' => $chief->id,
            ]);
            $link->forceFill([
                'secret' => bin2hex(random_bytes(32)),
                'status' => HrLink::CONNECTED,
                'share_org' => true, 'share_directory' => true, 'share_leave' => true,
                'last_contact_at' => $now->subMinutes(7 + $index * 4),
                'last_sync_at' => $now->subMinutes(7 + $index * 4),
                'last_full_sync_at' => $now->setTime(2, 40),
            ])->save();

            $this->organisation($link, $subsidiary);
            $people = $this->people($link, $subsidiary, $index);
            $this->figures($link, $subsidiary);
            $this->leaveAndAttendance($link, $people);
            $this->log($link, $subsidiary['people']);

            if ($index === 0) {
                $this->waitingTransfer($link, $subsidiary);
            }
        }
    }

    /** @param  array<string, mixed>  $subsidiary */
    private function organisation(HrLink $link, array $subsidiary): void
    {
        HrLinkOrgUnit::query()->create(['link_id' => $link->id, 'kind' => 'country', 'external_id' => $subsidiary['country'], 'name' => $subsidiary['country'], 'country' => $subsidiary['country'], 'is_branch' => false, 'is_active' => true]);
        HrLinkOrgUnit::query()->create(['link_id' => $link->id, 'kind' => 'company', 'external_id' => '1', 'name' => str_replace(' Subsidiary', ' Trading', $subsidiary['name']), 'country' => $subsidiary['country'], 'city' => $subsidiary['city'], 'currency' => $subsidiary['currency'], 'is_branch' => false, 'is_active' => true]);

        foreach (self::DEPARTMENTS as $number => $department) {
            HrLinkOrgUnit::query()->create(['link_id' => $link->id, 'kind' => 'department', 'external_id' => (string) ($number + 1), 'name' => $department, 'is_branch' => false, 'is_active' => true]);
        }
    }

    /**
     * @param  array<string, mixed>  $subsidiary
     * @return list<string> The people's ids at the subsidiary.
     */
    private function people(HrLink $link, array $subsidiary, int $index): array
    {
        $ids = [];
        $domain = Str::before(Str::after($subsidiary['url'], 'https://'), '.').'.example.com';

        for ($number = 1; $number <= $subsidiary['people']; $number++) {
            $first = self::FIRST[($number + $index * 5) % count(self::FIRST)];
            $last = self::LAST[($number * 7 + $index) % count(self::LAST)];
            $id = (string) (100 + $number);
            $left = $number % 11 === 0;

            HrLinkPerson::query()->create([
                'link_id' => $link->id,
                'external_id' => $id,
                'name' => 'SAMPLE '.$first.' '.$last,
                'work_email' => Str::lower($first.'.'.$last.$number).'@'.$domain,
                'job_title' => self::TITLES[$number % count(self::TITLES)],
                'company_external_id' => '1',
                'department_external_id' => (string) ($number % count(self::DEPARTMENTS) + 1),
                'manager_external_id' => $number === 1 ? null : '101',
                'joined_on' => $this->demo->today->subDays(90 + $number * 53)->toDateString(),
                'left_on' => $left ? $this->demo->today->subDays($number * 3)->toDateString() : null,
                'status' => $left ? 'left' : 'active',
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    /** @param  array<string, mixed>  $subsidiary */
    private function figures(HrLink $link, array $subsidiary): void
    {
        $headcount = $subsidiary['headcount'] - 14;

        for ($back = 11; $back >= 0; $back--) {
            $joiners = $this->demo->rand(1, 5);
            $leavers = $this->demo->rand(0, 3);
            $headcount += $joiners - $leavers;

            HrLinkFigure::query()->create([
                'link_id' => $link->id,
                'company_external_id' => '1',
                'month' => $this->demo->today->startOfMonth()->subMonths($back)->format('Y-m'),
                'headcount' => $headcount,
                'joiners' => $joiners,
                'leavers' => $leavers,
                'attrition' => $back === 0 ? round($this->demo->rand(40, 120) / 10, 1) : null,
                'absence_rate' => $back === 0 ? round($this->demo->rand(5, 30) / 10, 1) : null,
                'late_rate' => $back === 0 ? round($this->demo->rand(10, 60) / 10, 1) : null,
            ]);
        }
    }

    /** @param  list<string>  $people */
    private function leaveAndAttendance(HrLink $link, array $people): void
    {
        foreach ($people as $number => $person) {
            $start = $this->demo->today->subDays($this->demo->rand(-20, 120));
            $days = $this->demo->rand(1, 5);

            HrLinkLeave::query()->create([
                'link_id' => $link->id, 'external_id' => 'L'.$person, 'person_external_id' => $person, 'kind' => $number % 4 === 0 ? 'Sick leave' : 'Annual leave',
                'starts_on' => $start->toDateString(), 'ends_on' => $start->addDays($days - 1)->toDateString(), 'days' => $days, 'status' => $number % 6 === 0 ? 'pending' : 'approved',
            ]);
            HrLinkLeaveBalance::query()->create([
                'link_id' => $link->id, 'person_external_id' => $person, 'year' => $this->demo->today->year, 'kind' => 'Annual leave',
                'allowance' => 30, 'taken' => $days, 'remaining' => 30 - $days,
            ]);

            for ($back = 1; $back <= 10; $back++) {
                $day = $this->demo->today->subDays($back);

                if ($day->isWeekend()) {
                    continue;
                }

                HrLinkAttendance::query()->create([
                    'link_id' => $link->id, 'person_external_id' => $person, 'work_date' => $day->toDateString(),
                    'status' => $this->demo->weighted(['present' => 88, 'late' => 8, 'absent' => 4]), 'hours' => 8,
                ]);
            }
        }
    }

    private function log(HrLink $link, int $people): void
    {
        foreach ([['organisation', 'full', 7, 1500], ['figures', 'full', 1, 1500], ['directory', 'full', $people, 1500], ['leave', 'changes', 3, 20], ['attendance', 'changes', 12, 5]] as [$dataset, $mode, $records, $minutesAgo]) {
            $at = $this->demo->today->setTime(9, 0)->subMinutes($minutesAgo);
            $log = new HrLinkSyncLog(['link_id' => $link->id, 'direction' => HrLinkSyncLog::RECEIVED, 'dataset' => $dataset, 'mode' => $mode, 'records' => $records, 'result' => HrLinkSyncLog::OK]);
            $log->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }
    }

    /** @param  array<string, mixed>  $subsidiary */
    private function waitingTransfer(HrLink $link, array $subsidiary): void
    {
        HrLinkTransfer::query()->create([
            'transfer_id' => $this->demo->uuid(),
            'direction' => HrLinkTransfer::INCOMING,
            'link_id' => $link->id,
            'origin_name' => $subsidiary['name'],
            'destination_name' => 'This install',
            'person_name' => 'SAMPLE Rania Nassar',
            'effective_on' => $this->demo->today->addDays(21)->toDateString(),
            'status' => HrLinkTransfer::WAITING,
            'pay_included' => false,
            'payload' => [
                'person' => [
                    'name' => 'SAMPLE Rania Nassar', 'work_email' => 'rania.nassar.transfer@levant-hr.example.com', 'job_title' => 'Planner', 'grade' => 'G6',
                    'employment_type' => 'employee', 'employee_no' => 'LEV-0142', 'joined_group_on' => $this->demo->today->subYears(3)->toDateString(),
                    'date_of_birth' => null, 'nationality' => 'JO', 'gender' => 'f', 'personal_phone' => null, 'emergency_contact' => null,
                ],
                'history' => [['date' => $this->demo->today->subYear()->toDateString(), 'kind' => 'promotion']],
                'balances' => [['key' => 'annual', 'label' => 'Annual leave', 'left' => 12.5]],
                'documents' => [['kind' => 'passport', 'expires_on' => $this->demo->today->addYears(4)->toDateString()], ['kind' => 'degree', 'expires_on' => null]],
                'pay' => null,
            ],
        ]);
    }
}
