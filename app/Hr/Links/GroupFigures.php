<?php

namespace App\Hr\Links;

use App\Hr\Access\Scope;
use App\Hr\LeaveStatus;
use App\Hr\Reports\Workforce;
use App\Models\HrLink;
use App\Models\HrLinkPay;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The Group page of a head office: this install's own figures beside what each linked subsidiary sent, never mixed into
 * this install's own records. Headcount and movement come from this install's Workforce and the subsidiaries' monthly
 * figures; the directory joins this install's people with the people received, each labelled with its install; leave,
 * attendance and pay are summed per install. A link that ended but whose data was kept is shown as no longer linked.
 */
class GroupFigures
{
    /** The key of this install in every per-install list. */
    public const HERE = 'here';

    public const PER_PAGE = 50;

    private const ATTENDANCE_SECONDS = 600;

    /** @var Collection<int, HrLink>|null */
    private ?Collection $links = null;

    public function __construct(
        private readonly Workforce $workforce,
        private readonly LinkIdentity $identity,
        private readonly LinkPayloads $payloads,
    ) {}

    /** @return Collection<int, HrLink> The subsidiary links with data to show, by id. */
    public function links(): Collection
    {
        return $this->links ??= HrLink::query()->where('side', HrLink::HEAD_OFFICE)
            ->where(fn ($links) => $links->where('status', '!=', HrLink::ENDED)->orWhere('data_kept', true))
            ->orderBy('remote_name')->get()->keyBy('id');
    }

    /** @return array<string, string> Every install by key, this one first. */
    public function installs(): array
    {
        return [self::HERE => $this->identity->name()] + $this->links()->mapWithKeys(fn (HrLink $link): array => [(string) $link->id => $link->remote_name])->all();
    }

    /**
     * Twelve months of headcount, joiners and leavers for the whole group, and the same per install.
     *
     * @return array{monthly: list<array{key: string, label: string, headcount: int, joiners: int, leavers: int}>, installs: list<array<string, mixed>>}
     */
    public function movement(CarbonImmutable $today): array
    {
        $here = $this->workforce->within(Scope::everyone())->monthly($today);
        $combined = $here;
        $installs = [$this->installRow(self::HERE, $this->identity->name(), null, $here, $today)];
        $keys = array_column($here, 'key');
        $figures = DB::table('hr_link_figures')->whereIn('link_id', $this->links()->keys())->whereIn('month', $keys)
            ->selectRaw('link_id, month, sum(headcount) as headcount, sum(joiners) as joiners, sum(leavers) as leavers')
            ->groupBy('link_id', 'month')->get()->groupBy('link_id');

        foreach ($this->links() as $link) {
            $rows = $figures->get($link->id, collect())->keyBy('month');
            $monthly = array_map(fn (array $month): array => [
                'key' => $month['key'],
                'label' => $month['label'],
                'headcount' => (int) ($rows->get($month['key'])->headcount ?? 0),
                'joiners' => (int) ($rows->get($month['key'])->joiners ?? 0),
                'leavers' => (int) ($rows->get($month['key'])->leavers ?? 0),
            ], $here);

            foreach ($monthly as $index => $month) {
                foreach (['headcount', 'joiners', 'leavers'] as $figure) {
                    $combined[$index][$figure] += $month[$figure];
                }
            }

            $installs[] = $this->installRow((string) $link->id, $link->remote_name, $link, $monthly, $today, $rows->isNotEmpty());
        }

        return ['monthly' => $combined, 'installs' => $installs];
    }

    /**
     * The combined directory, a page at a time.
     *
     * @param  array{q?: string|null, install?: string|null, company?: string|null}  $filters
     */
    public function directory(array $filters, int $page = 1): LengthAwarePaginator
    {
        return DB::query()->fromSub($this->directoryQuery($filters), 'people')
            ->orderBy('name')->orderBy('install_key')->orderBy('person_key')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /**
     * The combined directory, every row, for a download.
     *
     * @param  array{q?: string|null, install?: string|null, company?: string|null}  $filters
     * @return iterable<array<string, mixed>>
     */
    public function directoryRows(array $filters): iterable
    {
        $installs = $this->installs();

        foreach (DB::query()->fromSub($this->directoryQuery($filters), 'people')->orderBy('name')->orderBy('install_key')->orderBy('person_key')->cursor() as $row) {
            yield [
                'install' => $installs[$row->install_key] ?? '',
                'name' => $row->name,
                'work_email' => $row->work_email,
                'job_title' => $row->job_title,
                'company' => $row->company_name,
                'department' => $row->department_name,
                'joined_on' => $row->joined_on === null ? null : substr((string) $row->joined_on, 0, 10),
                'status' => $row->status,
            ];
        }
    }

    /**
     * The companies to filter the directory by, per install.
     *
     * @return array<string, string> By "<install key>:<company id>".
     */
    public function companyChoices(): array
    {
        $choices = [];
        $installs = $this->installs();

        foreach (DB::table('hr_companies')->where('kind', 'company')->orderBy('name')->get(['id', 'name']) as $company) {
            $choices[self::HERE.':'.$company->id] = $installs[self::HERE].': '.$company->name;
        }

        foreach (DB::table('hr_link_org_units')->whereIn('link_id', $this->links()->keys())->where('kind', 'company')->where('is_branch', false)->orderBy('name')->get(['link_id', 'external_id', 'name']) as $company) {
            $choices[$company->link_id.':'.$company->external_id] = ($installs[(string) $company->link_id] ?? '').': '.$company->name;
        }

        return $choices;
    }

    /**
     * Leave and attendance per install: approved leave days starting this year, people on leave today, and the absence
     * and late rates over the last thirty days.
     *
     * @return list<array<string, mixed>>
     */
    public function leaveAndAttendance(CarbonImmutable $today): array
    {
        $from = $today->subDays(29)->toDateString();
        [$employed, $bindings] = Workforce::employedSql($today);
        $ids = $this->workforce->within(Scope::everyone())->staff()->whereRaw($employed, $bindings)->where('users.is_active', true)
            ->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        $rates = Cache::remember('hr-group-attendance:'.$today->toDateString().':'.md5(implode(',', $ids)), self::ATTENDANCE_SECONDS, fn (): array => $this->payloads->attendanceRates($ids, $today));
        $approved = LeaveRequest::query()->where('status', LeaveStatus::Approved->value);

        $rows = [[
            'key' => self::HERE,
            'name' => $this->identity->name(),
            'shared' => true,
            'days' => (float) (clone $approved)->whereDate('starts_on', '>=', $today->startOfYear()->toDateString())->whereDate('starts_on', '<=', $today->endOfYear()->toDateString())->sum('days'),
            'away' => (clone $approved)->whereDate('starts_on', '<=', $today->toDateString())->whereDate('ends_on', '>=', $today->toDateString())->distinct()->count('user_id'),
            'absent_rate' => $rates['absent_rate'],
            'late_rate' => $rates['late_rate'],
            'fresh' => null,
        ]];

        foreach ($this->links() as $link) {
            $leave = DB::table('hr_link_leave')->where('link_id', $link->id)->where('status', 'approved');
            $counts = DB::table('hr_link_attendance')->where('link_id', $link->id)->where('work_date', '>=', $from)->where('status', '!=', 'leave')
                ->selectRaw("count(*) as days, sum(case when status = 'absent' then 1 else 0 end) as absent, sum(case when status = 'late' then 1 else 0 end) as late")->first();
            $days = (int) ($counts->days ?? 0);

            $rows[] = [
                'key' => (string) $link->id,
                'name' => $link->remote_name,
                'link' => $link,
                'shared' => $link->share_leave,
                'days' => (float) (clone $leave)->where('starts_on', '>=', $today->startOfYear()->toDateString())->where('starts_on', '<=', $today->endOfYear()->toDateString())->sum('days'),
                'away' => (clone $leave)->where('starts_on', '<=', $today->toDateString())->where('ends_on', '>=', $today->toDateString())->distinct()->count('person_external_id'),
                'absent_rate' => $days > 0 ? round((int) $counts->absent / $days * 100, 1) : null,
                'late_rate' => $days > 0 ? round((int) $counts->late / $days * 100, 1) : null,
                'fresh' => $link->last_sync_at,
            ];
        }

        return $rows;
    }

    /**
     * Pay per install where it was agreed: how many people's pay components arrived, and the totals of the latest
     * approved payroll month per currency. This install's own runs are counted the same way.
     *
     * @return list<array<string, mixed>>
     */
    public function pay(CarbonImmutable $today): array
    {
        $rows = [['key' => self::HERE, 'name' => $this->identity->name(), 'people' => null, 'runs' => $this->latestRuns($this->payloads->payRuns($today)), 'fresh' => null]];

        foreach ($this->links() as $link) {
            if (! $link->payAgreed()) {
                continue;
            }

            $received = HrLinkPay::query()->where('link_id', $link->id)->get();
            $rows[] = [
                'key' => (string) $link->id,
                'name' => $link->remote_name,
                'people' => $received->where('kind', HrLinkPay::COMPONENTS)->count(),
                'runs' => $this->latestRuns($received->where('kind', HrLinkPay::RUN)->map(fn (HrLinkPay $pay): array => (array) $pay->data)->values()->all()),
                'fresh' => $link->last_sync_at,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $runs
     * @return array{period: string|null, totals: list<array{currency: string, people: int, gross: float, deductions: float, net: float}>}
     */
    private function latestRuns(array $runs): array
    {
        if ($runs === []) {
            return ['period' => null, 'totals' => []];
        }

        $latest = max(array_map(fn (array $run): int => (int) $run['year'] * 100 + (int) $run['month'], $runs));
        $totals = [];

        foreach ($runs as $run) {
            if ((int) $run['year'] * 100 + (int) $run['month'] !== $latest) {
                continue;
            }

            $currency = (string) $run['currency'];
            $totals[$currency] ??= ['currency' => $currency, 'people' => 0, 'gross' => 0.0, 'deductions' => 0.0, 'net' => 0.0];

            foreach (['people', 'gross', 'deductions', 'net'] as $figure) {
                $totals[$currency][$figure] += $run[$figure];
            }
        }

        ksort($totals);

        return ['period' => CarbonImmutable::create(intdiv($latest, 100), $latest % 100, 1)->format('M Y'), 'totals' => array_values($totals)];
    }

    /**
     * @param  list<array{headcount: int, joiners: int, leavers: int}>  $monthly
     * @return array<string, mixed>
     */
    private function installRow(string $key, string $name, ?HrLink $link, array $monthly, CarbonImmutable $today, bool $hasFigures = true): array
    {
        $attrition = $this->workforce->attrition($today, $monthly);

        return [
            'key' => $key,
            'name' => $name,
            'link' => $link,
            'shared' => $link === null || $link->share_org,
            'has_figures' => $hasFigures,
            'headcount' => (int) ($monthly[count($monthly) - 1]['headcount'] ?? 0),
            'joiners' => array_sum(array_column($monthly, 'joiners')),
            'leavers' => array_sum(array_column($monthly, 'leavers')),
            'attrition' => $attrition['rate'],
            'fresh' => $link?->last_sync_at,
        ];
    }

    /** @param  array{q?: string|null, install?: string|null, company?: string|null}  $filters */
    private function directoryQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['q'] ?? ''));
        $install = (string) ($filters['install'] ?? '');
        [$companyInstall, $companyId] = array_pad(explode(':', (string) ($filters['company'] ?? ''), 2), 2, '');
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';
        $matches = fn (Builder $query, string $name, string $email, string $title): Builder => $search === '' ? $query : $query->where(fn (Builder $words) => $words
            ->whereRaw('lower('.$name.') like ?', [$like])->orWhereRaw('lower(coalesce('.$email.", '')) like ?", [$like])->orWhereRaw('lower(coalesce('.$title.", '')) like ?", [$like]));

        $here = DB::table('users')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'users.id')
            ->leftJoin('hr_companies as hc', 'hc.id', '=', 'ep.company_id')
            ->leftJoin('departments as d', 'd.id', '=', 'users.department_id')
            ->where(fn (Builder $people) => $people->whereNull('users.role')->orWhereNotIn('users.role', LinkPayloads::machineRoles()))
            ->selectRaw("'".self::HERE."' as install_key, cast(users.id as char(20)) as person_key, users.name as name, coalesce(ep.work_email, users.email) as work_email, ep.designation as job_title, hc.name as company_name, d.name as department_name, ep.joined_on as joined_on, case when ep.left_on is not null then 'left' when users.is_active = 1 then 'active' else 'inactive' end as status");
        $matches($here, 'users.name', 'coalesce(ep.work_email, users.email)', 'ep.designation');

        if ($companyInstall === self::HERE && $companyId !== '') {
            $here->where(fn (Builder $query) => $query->where('ep.company_id', (int) $companyId)->orWhereIn('ep.company_id', DB::table('hr_companies')->where('parent_id', (int) $companyId)->select('id')));
        }

        $received = DB::table('hr_link_people as lp')
            ->leftJoin('hr_link_org_units as lc', fn ($join) => $join->on('lc.link_id', '=', 'lp.link_id')->on('lc.external_id', '=', 'lp.company_external_id')->where('lc.kind', '=', 'company'))
            ->leftJoin('hr_link_org_units as ld', fn ($join) => $join->on('ld.link_id', '=', 'lp.link_id')->on('ld.external_id', '=', 'lp.department_external_id')->where('ld.kind', '=', 'department'))
            ->whereIn('lp.link_id', $this->links()->keys()->all() ?: [0])
            ->selectRaw('cast(lp.link_id as char(20)) as install_key, lp.external_id as person_key, lp.name as name, lp.work_email as work_email, lp.job_title as job_title, lc.name as company_name, ld.name as department_name, lp.joined_on as joined_on, lp.status as status');
        $matches($received, 'lp.name', 'lp.work_email', 'lp.job_title');

        if ($companyInstall !== '' && $companyInstall !== self::HERE && $companyId !== '') {
            $received->where('lp.link_id', (int) $companyInstall)->where('lp.company_external_id', $companyId);
        }

        if ($install === self::HERE || ($companyInstall === self::HERE && $companyId !== '')) {
            return $here;
        }

        if (($install !== '' && ctype_digit($install)) || ($companyInstall !== '' && $companyId !== '')) {
            return $install !== '' && ctype_digit($install) ? $received->where('lp.link_id', (int) $install) : $received;
        }

        return $here->unionAll($received);
    }
}
