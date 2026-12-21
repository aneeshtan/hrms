<?php

namespace App\Hr\Links;

use App\Audit\AuditLogger;
use App\Models\HrLink;
use App\Models\HrLinkPay;
use App\Models\HrLinkSyncLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The head office's side of a sync: checks everything a subsidiary sends as untrusted input (shape, types, lengths,
 * allowed values and at most MAX_RECORDS records a call) and keeps it in the link's own tables, never in this
 * install's organisation, accounts or employee files. Writing the same record twice changes nothing. A dataset the
 * subsidiary stopped sharing is removed here at once, and so is pay when this install does not accept it. At the end of
 * a nightly full sync, rows of a dataset that the run did not send are removed: the subsidiary no longer has them.
 */
class LinkReceiver
{
    public const MAX_RECORDS = 500;

    /** Each dataset: the switch that must be on for it, and the table it is kept in. */
    public const DATASETS = [
        'organisation' => ['switch' => 'share_org', 'table' => 'hr_link_org_units'],
        'figures' => ['switch' => 'share_org', 'table' => 'hr_link_figures'],
        'directory' => ['switch' => 'share_directory', 'table' => 'hr_link_people'],
        'leave' => ['switch' => 'share_leave', 'table' => 'hr_link_leave'],
        'balances' => ['switch' => 'share_leave', 'table' => 'hr_link_leave_balances'],
        'attendance' => ['switch' => 'share_leave', 'table' => 'hr_link_attendance'],
        'pay_components' => ['switch' => 'share_pay', 'table' => 'hr_link_pay'],
        'pay_runs' => ['switch' => 'share_pay', 'table' => 'hr_link_pay'],
    ];

    /** The tables a head office keeps what it received in. */
    public const TABLES = ['hr_link_org_units', 'hr_link_figures', 'hr_link_people', 'hr_link_leave', 'hr_link_leave_balances', 'hr_link_attendance', 'hr_link_pay'];

    private const ID = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:\-]+$/'];

    private const REQUIRED_ID = ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:\-]+$/'];

    private const MONEY = ['required', 'numeric', 'min:0', 'max:1000000000'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Takes one sync call.
     *
     * @param  array<string, mixed>  $message
     * @return array{records: int, removed: int}
     *
     * @throws ValidationException
     */
    public function receive(HrLink $link, array $message): array
    {
        $envelope = Validator::make($message, [
            'dataset' => ['required', 'string', Rule::in(array_keys(self::DATASETS))],
            'mode' => ['required', 'string', Rule::in(['changes', 'full'])],
            'run' => ['nullable', 'required_if:mode,full', 'string', 'regex:/^[a-z0-9]{16}$/'],
            'final' => ['required', 'boolean'],
            'sharing' => ['required', 'array:org,directory,leave,pay'],
            'sharing.org' => ['required', 'boolean'],
            'sharing.directory' => ['required', 'boolean'],
            'sharing.leave' => ['required', 'boolean'],
            'sharing.pay' => ['required', 'boolean'],
            'records' => ['present', 'array', 'list', 'max:'.self::MAX_RECORDS],
        ])->validate();

        $this->takeSharing($link, $envelope['sharing']);
        $dataset = $envelope['dataset'];
        $switch = self::DATASETS[$dataset]['switch'];

        $withheld = ! $link->{$switch} || ($switch === 'share_pay' && ! $link->accept_pay);

        if ($withheld && $envelope['records'] === []) {
            $link->forceFill(['last_sync_at' => now()])->save();

            return ['records' => 0, 'removed' => 0];
        }

        if (! $link->{$switch}) {
            throw ValidationException::withMessages(['dataset' => 'This dataset is not shared on this link.']);
        }

        if ($switch === 'share_pay' && ! $link->accept_pay) {
            throw ValidationException::withMessages(['dataset' => 'This head office does not accept pay on this link.']);
        }

        $records = Validator::make(['records' => $envelope['records']], $this->rules($dataset))->validate()['records'];
        $run = $envelope['mode'] === 'full' ? $envelope['run'] : null;

        DB::transaction(fn () => $this->store($link, $dataset, $records, $run));

        $removed = 0;

        if ($run !== null && $envelope['final']) {
            $removed = $this->sweep($link, $dataset, $run);
        }

        $link->forceFill(['last_sync_at' => now()] + ($run !== null && $envelope['final'] ? ['last_full_sync_at' => now()] : []))->save();
        HrLinkSyncLog::query()->create([
            'link_id' => $link->id, 'direction' => HrLinkSyncLog::RECEIVED, 'dataset' => $dataset, 'mode' => $envelope['mode'],
            'records' => count($records), 'result' => HrLinkSyncLog::OK, 'error' => $removed > 0 ? $removed.' removed: no longer at the subsidiary.' : null,
        ]);

        return ['records' => count($records), 'removed' => $removed];
    }

    /**
     * Keeps the subsidiary's sharing choices and removes at once what it no longer shares.
     *
     * @param  array{org: bool, directory: bool, leave: bool, pay: bool}  $sharing
     */
    public function takeSharing(HrLink $link, array $sharing): void
    {
        $link->forceFill([
            'share_org' => (bool) $sharing['org'],
            'share_directory' => (bool) $sharing['directory'],
            'share_leave' => (bool) $sharing['leave'],
            'share_pay' => (bool) $sharing['pay'],
        ]);
        $changed = $link->getDirty();
        $link->save();

        foreach (self::DATASETS as $dataset => $definition) {
            $withheld = ! $link->{$definition['switch']} || ($definition['switch'] === 'share_pay' && ! $link->accept_pay);

            if ($withheld) {
                $this->forgetDataset($link, $dataset);
            }
        }

        if ($changed !== []) {
            $this->audit->record('hr_link_remote_sharing_changed', null, 'hr_link', $link->id, null, $changed + ['install' => $link->remote_name], withoutClient: true);
        }
    }

    /**
     * Removes every row received on a link. The link row itself and its sync log stay as a record that it existed.
     *
     * @return int How many rows were removed.
     */
    public function eraseAll(HrLink $link, ?User $actor, string $why): int
    {
        $removed = 0;

        DB::transaction(function () use ($link, &$removed): void {
            foreach (self::TABLES as $table) {
                $removed += DB::table($table)->where('link_id', $link->id)->delete();
            }

            $removed += DB::table('hr_link_transfers')->where('link_id', $link->id)->where('direction', '!=', 'outgoing')->delete();
            $link->forceFill(['data_kept' => false, 'share_org' => false, 'share_directory' => false, 'share_leave' => false, 'share_pay' => false])->save();
        });

        $this->audit->record('hr_link_data_erased', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'rows' => $removed, 'why' => $why], withoutClient: $actor === null);

        return $removed;
    }

    /** Removes the rows of one dataset received on a link. */
    public function forgetDataset(HrLink $link, string $dataset): int
    {
        $query = DB::table(self::DATASETS[$dataset]['table'])->where('link_id', $link->id);

        if ($dataset === 'pay_components' || $dataset === 'pay_runs') {
            $query->where('kind', $dataset === 'pay_runs' ? HrLinkPay::RUN : HrLinkPay::COMPONENTS);
        }

        return $query->delete();
    }

    /** @return array<string, list<mixed>> */
    private function rules(string $dataset): array
    {
        $date = ['nullable', 'date_format:Y-m-d'];

        $fields = match ($dataset) {
            'organisation' => [
                'kind' => ['required', Rule::in(['country', 'company', 'department'])],
                'id' => self::REQUIRED_ID,
                'parent_id' => self::ID,
                'name' => ['required', 'string', 'max:160'],
                'country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
                'city' => ['nullable', 'string', 'max:120'],
                'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
                'branch' => ['sometimes', 'boolean'],
                'active' => ['required', 'boolean'],
            ],
            'figures' => [
                'company_id' => self::REQUIRED_ID,
                'month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
                'headcount' => ['required', 'integer', 'min:0', 'max:10000000'],
                'joiners' => ['required', 'integer', 'min:0', 'max:10000000'],
                'leavers' => ['required', 'integer', 'min:0', 'max:10000000'],
                'attrition' => ['nullable', 'numeric', 'min:0', 'max:10000'],
                'absence_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'late_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            ],
            'directory' => [
                'id' => self::REQUIRED_ID,
                'name' => ['required', 'string', 'max:160'],
                'work_email' => ['nullable', 'string', 'max:191', 'email'],
                'job_title' => ['nullable', 'string', 'max:160'],
                'company_id' => self::ID,
                'branch_id' => self::ID,
                'department_id' => self::ID,
                'grade' => ['nullable', 'string', 'max:80'],
                'manager_id' => self::ID,
                'joined_on' => $date,
                'left_on' => $date,
                'status' => ['required', Rule::in(['active', 'left', 'inactive'])],
            ],
            'leave' => [
                'id' => self::REQUIRED_ID,
                'person_id' => self::REQUIRED_ID,
                'kind' => ['required', 'string', 'max:80'],
                'starts_on' => ['required', 'date_format:Y-m-d'],
                'ends_on' => ['required', 'date_format:Y-m-d'],
                'days' => ['required', 'numeric', 'min:0', 'max:366'],
                'status' => ['required', Rule::in(['pending', 'approved', 'declined', 'cancelled'])],
            ],
            'balances' => [
                'person_id' => self::REQUIRED_ID,
                'year' => ['required', 'integer', 'min:2000', 'max:2100'],
                'kind_key' => ['nullable', 'string', 'max:60'],
                'kind' => ['required', 'string', 'max:80'],
                'allowance' => ['nullable', 'numeric', 'min:-1000', 'max:1000'],
                'taken' => ['required', 'numeric', 'min:0', 'max:1000'],
                'left' => ['nullable', 'numeric', 'min:-1000', 'max:1000'],
            ],
            'attendance' => [
                'person_id' => self::REQUIRED_ID,
                'date' => ['required', 'date_format:Y-m-d'],
                'status' => ['required', Rule::in(LinkPayloads::ATTENDANCE_STATUSES)],
                'hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            ],
            'pay_components' => [
                'person_id' => self::REQUIRED_ID,
                'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
                'basic' => self::MONEY,
                'housing' => self::MONEY,
                'transport' => self::MONEY,
                'other' => self::MONEY,
            ],
            'pay_runs' => [
                'id' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._:\-]+$/'],
                'company_id' => self::ID,
                'year' => ['required', 'integer', 'min:2000', 'max:2100'],
                'month' => ['required', 'integer', 'min:1', 'max:12'],
                'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
                'people' => ['required', 'integer', 'min:0', 'max:1000000'],
                'gross' => self::MONEY,
                'deductions' => self::MONEY,
                'net' => self::MONEY,
            ],
        };

        $rules = ['records' => ['present', 'array', 'list', 'max:'.self::MAX_RECORDS], 'records.*' => ['required', 'array:'.implode(',', array_keys($fields))]];

        foreach ($fields as $field => $fieldRules) {
            $rules['records.*.'.$field] = $fieldRules;
        }

        return $rules;
    }

    /** @param  list<array<string, mixed>>  $records */
    private function store(HrLink $link, string $dataset, array $records, ?string $run): void
    {
        if ($records === []) {
            return;
        }

        $now = now();
        $base = ['link_id' => $link->id, 'created_at' => $now, 'updated_at' => $now];
        $seen = $run === null ? [] : ['seen_run' => $run];

        if ($dataset === 'pay_components' || $dataset === 'pay_runs') {
            foreach ($records as $record) {
                $kind = $dataset === 'pay_runs' ? HrLinkPay::RUN : HrLinkPay::COMPONENTS;
                $externalId = $dataset === 'pay_runs' ? $record['id'] : $record['person_id'];
                $row = HrLinkPay::query()->firstOrNew(['link_id' => $link->id, 'kind' => $kind, 'external_id' => $externalId]);
                $row->forceFill(['data' => $record] + $seen)->save();
            }

            return;
        }

        [$rows, $unique] = match ($dataset) {
            'organisation' => [array_map(fn (array $r): array => $base + $seen + [
                'kind' => $r['kind'], 'external_id' => $r['id'], 'parent_external_id' => $r['parent_id'] ?? null, 'name' => $r['name'],
                'country' => $r['country'] ?? null, 'city' => $r['city'] ?? null, 'currency' => $r['currency'] ?? null,
                'is_branch' => (bool) ($r['branch'] ?? false), 'is_active' => (bool) $r['active'],
            ], $records), ['link_id', 'kind', 'external_id']],
            'figures' => [array_map(fn (array $r): array => $base + $seen + [
                'company_external_id' => $r['company_id'], 'month' => $r['month'], 'headcount' => $r['headcount'], 'joiners' => $r['joiners'],
                'leavers' => $r['leavers'], 'attrition' => $r['attrition'] ?? null, 'absence_rate' => $r['absence_rate'] ?? null, 'late_rate' => $r['late_rate'] ?? null,
            ], $records), ['link_id', 'company_external_id', 'month']],
            'directory' => [array_map(fn (array $r): array => $base + $seen + [
                'external_id' => $r['id'], 'name' => $r['name'], 'work_email' => $r['work_email'] ?? null, 'job_title' => $r['job_title'] ?? null,
                'company_external_id' => $r['company_id'] ?? null, 'branch_external_id' => $r['branch_id'] ?? null, 'department_external_id' => $r['department_id'] ?? null,
                'grade' => $r['grade'] ?? null, 'manager_external_id' => $r['manager_id'] ?? null, 'joined_on' => $r['joined_on'] ?? null,
                'left_on' => $r['left_on'] ?? null, 'status' => $r['status'],
            ], $records), ['link_id', 'external_id']],
            'leave' => [array_map(fn (array $r): array => $base + $seen + [
                'external_id' => $r['id'], 'person_external_id' => $r['person_id'], 'kind' => $r['kind'], 'starts_on' => $r['starts_on'],
                'ends_on' => $r['ends_on'], 'days' => $r['days'], 'status' => $r['status'],
            ], $records), ['link_id', 'external_id']],
            'balances' => [array_map(fn (array $r): array => $base + $seen + [
                'person_external_id' => $r['person_id'], 'year' => $r['year'], 'kind' => $r['kind'], 'allowance' => $r['allowance'] ?? null,
                'taken' => $r['taken'], 'remaining' => $r['left'] ?? null,
            ], $records), ['link_id', 'person_external_id', 'year', 'kind']],
            'attendance' => [array_map(fn (array $r): array => $base + $seen + [
                'person_external_id' => $r['person_id'], 'work_date' => $r['date'], 'status' => $r['status'], 'hours' => $r['hours'] ?? null,
            ], $records), ['link_id', 'person_external_id', 'work_date']],
        };

        $rows = array_values(array_column(array_map(fn (array $row): array => [implode('|', array_map(fn (string $column): string => (string) $row[$column], $unique)), $row], $rows), 1, 0));
        $update = array_values(array_diff(array_keys($rows[0]), [...$unique, 'created_at']));
        DB::table(self::DATASETS[$dataset]['table'])->upsert($rows, $unique, $update);
    }

    /** Removes the rows of a dataset a full run did not send. */
    private function sweep(HrLink $link, string $dataset, string $run): int
    {
        $query = DB::table(self::DATASETS[$dataset]['table'])->where('link_id', $link->id)
            ->where(fn ($rows) => $rows->whereNull('seen_run')->orWhere('seen_run', '!=', $run));

        if ($dataset === 'pay_components' || $dataset === 'pay_runs') {
            $query->where('kind', $dataset === 'pay_runs' ? HrLinkPay::RUN : HrLinkPay::COMPONENTS);
        }

        return $query->delete();
    }
}
