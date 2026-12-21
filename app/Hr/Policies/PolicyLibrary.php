<?php

namespace App\Hr\Policies;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Documents\MalwareScanner;
use App\Hr\Access\Scope;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrPolicy;
use App\Models\HrPolicyReminder;
use App\Models\HrPolicySignature;
use App\Models\HrPolicyVersion;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Policies and handbooks. HR uploads the final PDF of each policy, says who it is for and whether it must be signed.
 * A new PDF becomes a new version: the old one stays as history, and a policy that must be signed is signed again by
 * everyone. A person signs only for themselves, and a signature is never removed.
 *
 * A policy for the whole group is kept by group HR; one for a company or country by HR covering it. Who has signed is
 * counted in the database and listed a page at a time, and reminders reach only the people the HR person looks after.
 */
final class PolicyLibrary
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    /** A yearly policy needs a fresh signature once the last one is older than this. */
    public const RESIGN_MONTHS = 12;

    /** @var Collection<int, User>|null */
    private ?Collection $staff = null;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly HrAccess $access,
        private readonly Audience $audience,
    ) {}

    /**
     * @param  array<string, mixed>  $input  Validated by the controller.
     *
     * @throws InvalidDocument|LeaveDenied when the PDF is refused; nothing is kept then.
     */
    public function add(array $input, UploadedFile $pdf, User $actor): HrPolicy
    {
        return DB::transaction(function () use ($input, $pdf, $actor): HrPolicy {
            $policy = HrPolicy::query()->create($this->details($input) + ['created_by' => $actor->id]);
            $version = $this->addVersion($policy, $input, $pdf, $actor);

            $this->audit->record('hr_policy_added', $actor, 'hr_policy', $policy->id, null, $this->facts($policy) + ['version' => $version->version_label]);

            return $policy;
        });
    }

    /**
     * Changes a policy's details and, when a PDF comes with it, puts a new version in force.
     *
     * @param  array<string, mixed>  $input  Validated by the controller.
     *
     * @throws InvalidDocument|LeaveDenied when the PDF is refused; nothing is changed then.
     */
    public function change(HrPolicy $policy, array $input, User $actor, ?UploadedFile $pdf = null): HrPolicy
    {
        return DB::transaction(function () use ($policy, $input, $actor, $pdf): HrPolicy {
            $before = $this->facts($policy);
            $policy->update($this->details($input));

            if ($pdf !== null) {
                $version = $this->addVersion($policy, $input, $pdf, $actor);
                // Everyone is reminded about the new version afresh.
                HrPolicyReminder::query()->where('hr_policy_id', $policy->id)->delete();
                $this->audit->record('hr_policy_version_added', $actor, 'hr_policy', $policy->id, null, ['version' => $version->version_label, 'effective_on' => $version->effective_on->toDateString()]);
            }

            $this->audit->record('hr_policy_changed', $actor, 'hr_policy', $policy->id, $before, $this->facts($policy));

            return $policy;
        });
    }

    public function archive(HrPolicy $policy, bool $archived, User $actor): void
    {
        $policy->update(['archived_at' => $archived ? now() : null]);
        $this->audit->record($archived ? 'hr_policy_archived' : 'hr_policy_restored', $actor, 'hr_policy', $policy->id, null, ['title' => $policy->title]);
    }

    /** The person accepts the version in force. Always for themselves: nobody signs for someone else. */
    public function sign(HrPolicy $policy, User $person, ?string $ip): HrPolicySignature
    {
        $waiting = $this->waitingFor(collect([$person]), collect([$policy]))[$person->id] ?? [];

        if ($policy->isArchived() || ! $policy->requires_signature || $policy->current_version_id === null) {
            throw new LeaveDenied('This policy does not need a signature.');
        }

        if (! $this->audience->includes($policy, $this->audience->facts(collect([$person]))[$person->id])) {
            throw new LeaveDenied('This policy is not addressed to you.');
        }

        if ($waiting === []) {
            throw new LeaveDenied('You have already accepted this version of the policy.');
        }

        $signature = HrPolicySignature::query()->create([
            'hr_policy_id' => $policy->id,
            'hr_policy_version_id' => $policy->current_version_id,
            'user_id' => $person->id,
            'signed_at' => now(),
            'ip' => $ip,
        ]);

        $this->audit->record('hr_policy_signed', $person, 'hr_policy', $policy->id, null, ['version_id' => $policy->current_version_id]);

        return $signature;
    }

    /** Whether the person keeps this policy: changes it, archives it and uploads new versions. */
    public function manages(User $user, HrPolicy $policy): bool
    {
        return $this->access->manages($user) && $this->audience->manages($user, $policy);
    }

    /**
     * A policy made by HR for part of the group must be for people inside that part.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws LeaveDenied
     */
    public function assertAudience(array $input, User $actor): void
    {
        $country = ($input['country_code'] ?? '') === '' ? null : (string) $input['country_code'];
        $company = ($input['company_id'] ?? '') === '' ? null : (int) $input['company_id'];

        if (! $this->audience->managesAudience($actor, $country, $company)) {
            throw new LeaveDenied('Choose a company or country you look after as who it is for: only HR for the whole group adds a policy for everyone.');
        }
    }

    /** The HR people who keep a policy open every version; anyone else opens the versions of a live policy addressed to them. */
    public function canOpen(User $user, HrPolicyVersion $version): bool
    {
        $policy = HrPolicy::query()->find($version->hr_policy_id);

        if ($policy !== null && $this->manages($user, $policy)) {
            return true;
        }

        return $policy !== null
            && ! $policy->isArchived()
            && $this->audience->includes($policy, $this->audience->facts(collect([$user]))[$user->id]);
    }

    /**
     * The live policies addressed to this person, those waiting for their signature first.
     *
     * `state` is to_sign, lapsed (a yearly signature that ran out), signed or read (no signature asked).
     *
     * @return Collection<int, array{policy: HrPolicy, state: string, signed_at: CarbonImmutable|null}>
     */
    public function forPerson(User $person): Collection
    {
        $policies = HrPolicy::query()->whereNull('archived_at')->whereNotNull('current_version_id')
            ->with('currentVersion')->orderBy('title')->get();
        $facts = $this->audience->facts(collect([$person]))[$person->id];
        $policies = $policies->filter(fn (HrPolicy $policy): bool => $this->audience->includes($policy, $facts))->values();
        $signed = $this->lastSigned($policies, [$person->id]);
        $waiting = $this->waitingFor(collect([$person]), $policies)[$person->id] ?? [];

        return $policies->map(function (HrPolicy $policy) use ($signed, $waiting, $person): array {
            $signedAt = $signed[$policy->current_version_id][$person->id] ?? null;

            return [
                'policy' => $policy,
                'state' => match (true) {
                    ! $policy->requires_signature => 'read',
                    isset($waiting[$policy->id]) => $waiting[$policy->id]['lapsed'] ? 'lapsed' : 'to_sign',
                    default => 'signed',
                },
                'signed_at' => $signedAt,
            ];
        })->sortBy(fn (array $row): int => in_array($row['state'], ['to_sign', 'lapsed'], true) ? 0 : 1)->values();
    }

    /** How many policies wait for this person's signature. */
    public function waitingCount(User $person): int
    {
        return count($this->waitingFor(collect([$person]))[$person->id] ?? []);
    }

    /**
     * The policies each of these people still has to sign: live, needing a signature, addressed to them, and either
     * never accepted in the version in force or, for a yearly policy, last accepted more than twelve months ago.
     *
     * @param  Collection<int, User>  $people
     * @param  Collection<int, HrPolicy>|null  $policies  Limits the check to these; every live policy otherwise.
     * @return array<int, array<int, array{policy: HrPolicy, lapsed: bool}>> By user id, then policy id.
     */
    public function waitingFor(Collection $people, ?Collection $policies = null): array
    {
        $policies = ($policies ?? HrPolicy::query()->whereNull('archived_at')->where('requires_signature', true)->orderBy('title')->get())
            ->filter(fn (HrPolicy $policy): bool => ! $policy->isArchived() && $policy->requires_signature && $policy->current_version_id !== null);
        $waiting = array_fill_keys($people->pluck('id')->all(), []);

        if ($policies->isEmpty() || $people->isEmpty()) {
            return $waiting;
        }

        $facts = $this->audience->facts($people);
        $signed = $this->lastSigned($policies, $people->pluck('id')->all());
        $cutoff = CarbonImmutable::now()->subMonthsNoOverflow(self::RESIGN_MONTHS);

        foreach ($people as $person) {
            foreach ($policies as $policy) {
                if (! $this->audience->includes($policy, $facts[$person->id])) {
                    continue;
                }

                $signedAt = $signed[$policy->current_version_id][$person->id] ?? null;
                $lapsed = $signedAt !== null && $policy->resign_yearly && $signedAt->lt($cutoff);

                if ($signedAt === null || $lapsed) {
                    $waiting[$person->id][$policy->id] = ['policy' => $policy, 'lapsed' => $lapsed];
                }
            }
        }

        return $waiting;
    }

    /**
     * For HR: everyone a policy that needs a signature is addressed to, and whether they have signed the version in
     * force.
     *
     * @param  Collection<int, HrPolicy>  $policies
     * @param  Collection<int, User>  $staff
     * @return array<int, list<array{person: User, state: string, signed_at: CarbonImmutable|null}>> By policy id.
     */
    public function signStatus(Collection $policies, Collection $staff): array
    {
        $policies = $policies->filter(fn (HrPolicy $policy): bool => $policy->requires_signature && $policy->current_version_id !== null);
        $facts = $this->audience->facts($staff);
        $signed = $this->lastSigned($policies, $staff->pluck('id')->all());
        $waiting = $this->waitingFor($staff, $policies);
        $status = [];

        foreach ($policies as $policy) {
            $status[$policy->id] = [];

            foreach ($staff as $person) {
                if (! $this->audience->includes($policy, $facts[$person->id])) {
                    continue;
                }

                $entry = $waiting[$person->id][$policy->id] ?? null;
                $signedAt = $signed[$policy->current_version_id][$person->id] ?? null;
                $status[$policy->id][] = [
                    'person' => $person,
                    'state' => match (true) {
                        $entry !== null && $entry['lapsed'] => 'lapsed',
                        $entry === null && $signedAt !== null => 'signed',
                        default => 'to_sign',
                    },
                    'signed_at' => $signedAt,
                ];
            }
        }

        return $status;
    }

    /**
     * Everyone on staff a policy is for, inside a scope, as a query matched in the database.
     *
     * @return Builder<User>
     */
    public function audienceQuery(HrPolicy $policy, ?Scope $people = null): Builder
    {
        return ($people ?? Scope::everyone())->constrainUsers($this->audience->constrainToAudience(Departments::staff(User::query()), $policy));
    }

    /**
     * For HR: how many people each policy that needs a signature is for, and how many have signed the version in
     * force (a yearly policy signed over a year ago counts as not signed). Two counting queries per policy.
     *
     * @param  Collection<int, HrPolicy>  $policies
     * @return array<int, array{for: int, signed: int}> By policy id.
     */
    public function signCounts(Collection $policies, Scope $people): array
    {
        $counts = [];

        foreach ($policies as $policy) {
            if (! $policy->requires_signature || $policy->current_version_id === null) {
                continue;
            }

            $counts[$policy->id] = [
                'for' => $this->audienceQuery($policy, $people)->count(),
                'signed' => $this->audienceQuery($policy, $people)->whereIn('users.id', $this->signedIds($policy))->count(),
            ];
        }

        return $counts;
    }

    /**
     * One page of the people a policy is for, with whether each has signed the version in force.
     *
     * @return LengthAwarePaginator<int, array{person: User, state: string, signed_at: CarbonImmutable|null}>
     */
    public function signPage(HrPolicy $policy, Scope $people, int $perPage = 50): LengthAwarePaginator
    {
        $page = $this->audienceQuery($policy, $people)->with('department:id,name')->orderBy('name')->orderBy('id')->paginate($perPage)->withQueryString();
        $signed = $this->lastSigned(collect([$policy]), $page->getCollection()->pluck('id')->all());
        $cutoff = CarbonImmutable::now()->subMonthsNoOverflow(self::RESIGN_MONTHS);

        return $page->through(function (User $person) use ($policy, $signed, $cutoff): array {
            $signedAt = $signed[$policy->current_version_id][$person->id] ?? null;

            return [
                'person' => $person,
                'state' => match (true) {
                    $signedAt === null => 'to_sign',
                    $policy->resign_yearly && $signedAt->lt($cutoff) => 'lapsed',
                    default => 'signed',
                },
                'signed_at' => $signedAt,
            ];
        });
    }

    /**
     * How many people inside a scope have at least one policy left to sign, read a chunk of people at a time.
     */
    public function peopleWaiting(Scope $people): int
    {
        $count = 0;

        $people->constrainUsers(Departments::staff(User::query()))->chunkById(500, function (Collection $chunk) use (&$count): void {
            $count += count(array_filter($this->waitingFor($chunk)));
        });

        return $count;
    }

    /**
     * Reminds everyone who has not signed this policy, among the people the actor looks after.
     *
     * @return int How many people were told.
     */
    public function remind(HrPolicy $policy, User $actor): int
    {
        $told = 0;

        $this->audienceQuery($policy, $this->access->managed($actor))->chunkById(500, function (Collection $chunk) use ($policy, &$told): void {
            foreach ($this->waitingFor($chunk, collect([$policy])) as $personId => $entries) {
                if ($entries !== []) {
                    $this->tell($chunk->firstWhere('id', $personId), collect($entries)->pluck('policy'));
                    $told++;
                }
            }
        });

        $this->audit->record('hr_policy_reminded', $actor, 'hr_policy', $policy->id, null, ['people' => $told]);

        return $told;
    }

    /**
     * The sign-all campaign: everyone on staff the actor looks after is reminded once about every policy they still
     * have to sign.
     */
    public function campaign(User $actor): int
    {
        $told = 0;

        $this->access->managed($actor)->constrainUsers(Departments::staff(User::query()))->chunkById(500, function (Collection $chunk) use (&$told): void {
            foreach ($this->waitingFor($chunk) as $personId => $entries) {
                if ($entries !== []) {
                    $this->tell($chunk->firstWhere('id', $personId), collect($entries)->pluck('policy'));
                    $told++;
                }
            }
        });

        $this->audit->record('hr_policy_campaign', $actor, null, null, null, ['people' => $told]);

        return $told;
    }

    /**
     * One bell for the policies a person still has to sign, noted so the daily reminder waits a week.
     *
     * @param  Collection<int, HrPolicy>  $policies
     */
    public function tell(User $person, Collection $policies, ?string $kind = null, ?string $title = null): void
    {
        $count = $policies->count();
        $names = $policies->take(5)->pluck('title')->implode(', ').($count > 5 ? ' and '.($count - 5).' more' : '');

        $person->notify(new HrNotice(
            $kind ?? HrNotice::POLICY_TO_SIGN,
            $title ?? ($count === 1 ? $policies->first()->title.' is waiting for your signature' : $count.' policies are waiting for your signature'),
            $count === 1 && $title === null ? 'Open it on the Policies page, read it and accept it.' : $names.'. Read and accept '.($count === 1 ? 'it' : 'them').' on the Policies page.',
            route('hr.policies.index'),
        ));

        $today = LeaveDesk::today()->toDateString();
        HrPolicyReminder::query()->upsert(
            $policies->map(fn (HrPolicy $policy): array => ['hr_policy_id' => $policy->id, 'user_id' => $person->id, 'last_reminded_on' => $today, 'created_at' => now(), 'updated_at' => now()])->all(),
            ['hr_policy_id', 'user_id'],
            ['last_reminded_on', 'updated_at'],
        );
    }

    /** @return Collection<int, User> Everyone on staff, by name. */
    public function staff(): Collection
    {
        return $this->staff ??= Departments::staff(User::query())->with('department:id,name')->orderBy('name')->get();
    }

    /** The ids of the people who accepted the version in force, recently enough for a yearly policy. */
    private function signedIds(HrPolicy $policy): \Illuminate\Database\Query\Builder
    {
        return HrPolicySignature::query()->toBase()
            ->select('user_id')
            ->where('hr_policy_version_id', $policy->current_version_id)
            ->when($policy->resign_yearly, fn ($signatures) => $signatures->where('signed_at', '>=', CarbonImmutable::now()->subMonthsNoOverflow(self::RESIGN_MONTHS)));
    }

    /**
     * When each person last accepted each version.
     *
     * @param  Collection<int, HrPolicy>  $policies
     * @param  list<int>  $userIds
     * @return array<int, array<int, CarbonImmutable>> By version id, then user id.
     */
    private function lastSigned(Collection $policies, array $userIds): array
    {
        $versions = $policies->pluck('current_version_id')->filter()->all();
        $signed = [];

        if ($versions === [] || $userIds === []) {
            return $signed;
        }

        $rows = HrPolicySignature::query()->toBase()
            ->whereIn('hr_policy_version_id', $versions)
            ->whereIn('user_id', $userIds)
            ->groupBy('hr_policy_version_id', 'user_id')
            ->selectRaw('hr_policy_version_id, user_id, max(signed_at) as last_signed_at')
            ->get();

        foreach ($rows as $row) {
            $signed[(int) $row->hr_policy_version_id][(int) $row->user_id] = CarbonImmutable::parse($row->last_signed_at);
        }

        return $signed;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function addVersion(HrPolicy $policy, array $input, UploadedFile $pdf, User $actor): HrPolicyVersion
    {
        $path = (string) $pdf->getRealPath();

        if ($pdf->getSize() > self::MAX_BYTES) {
            throw new LeaveDenied('The PDF is larger than 15 MB.');
        }

        if ((new finfo(FILEINFO_MIME_TYPE))->file($path) !== 'application/pdf') {
            throw new LeaveDenied('Upload the policy as a PDF.');
        }

        $this->scanner->assertClean($path);

        $version = $policy->versions()->create([
            'version_label' => $input['version_label'],
            'effective_on' => $input['effective_on'],
            'created_by' => $actor->id,
        ]);

        // The store's own limit is lower than a handbook needs; it is lifted for this one upload only.
        $limit = config('hr.documents.max_bytes');
        config(['hr.documents.max_bytes' => max((int) $limit, self::MAX_BYTES)]);

        try {
            $stored = $this->store->storeUpload($pdf, 'hr_policy', $version, $actor);
        } finally {
            config(['hr.documents.max_bytes' => $limit]);
        }

        $version->update(['document_id' => $stored->id]);
        $policy->update(['current_version_id' => $version->id]);

        return $version;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function details(array $input): array
    {
        $yearly = (bool) ($input['resign_yearly'] ?? false);
        $blank = fn (string $key): mixed => ($input[$key] ?? '') === '' ? null : $input[$key];

        return [
            'title' => trim((string) $input['title']),
            'summary' => $blank('summary'),
            'category' => $input['category'],
            'important' => (bool) ($input['important'] ?? false),
            // A policy signed again every year is one that needs a signature.
            'requires_signature' => $yearly || ($input['requires_signature'] ?? false),
            'resign_yearly' => $yearly,
            'department_id' => $blank('department_id'),
            'country_code' => $blank('country_code') === null ? null : strtoupper((string) $input['country_code']),
            'company_id' => $blank('company_id'),
            ...Audience::gradeLimit($input),
        ];
    }

    /** @return array<string, mixed> */
    private function facts(HrPolicy $policy): array
    {
        return $policy->only(['title', 'category', 'important', 'requires_signature', 'resign_yearly', 'department_id', 'country_code', 'company_id', 'grade_ids', 'grades_excluded']);
    }
}
