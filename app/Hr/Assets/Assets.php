<?php

namespace App\Hr\Assets;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrAsset;
use App\Models\HrAssetEvent;
use App\Models\HrSeparation;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Company assets issued to people. HR keeps the assets of the companies and branches it looks after: it adds one with
 * its kind, tag or serial and, if it wishes, its value; issues it to a person it looks after with the date and the
 * condition; takes it back the same way; or records it lost or written off with a reason. Each step is kept in the
 * asset's history and the audit log. The kinds of asset are the group's, kept by HR for the whole group.
 *
 * A person sees what they hold on their own file, never its value. A leaver's exit is not cleared (their final
 * settlement is not finalised) while they still hold assets, unless HR who looks after them records an override with
 * a reason, which is audited.
 */
final class Assets
{
    public const KINDS_SETTING = 'hr.asset_kinds';

    public const DEFAULT_KINDS = ['Laptop', 'Phone', 'SIM', 'Access card', 'Vehicle', 'Other'];

    public const MAX_KINDS = 30;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SettingsStore $settings,
    ) {}

    /** @return list<string> */
    public function kinds(): array
    {
        $saved = $this->settings->get(self::KINDS_SETTING);

        return is_array($saved) && $saved !== [] ? array_values(array_map('strval', $saved)) : self::DEFAULT_KINDS;
    }

    /** One kind per line; HR for the whole group only. Kinds already on assets stay on them. */
    public function saveKinds(string $text, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $kinds = array_slice(array_values(array_unique(array_filter(array_map(
            fn (string $line): string => mb_substr(trim($line), 0, 40),
            preg_split('/\R/', $text) ?: [],
        ), fn (string $line): bool => $line !== ''))), 0, self::MAX_KINDS);

        if ($kinds === []) {
            throw new LeaveDenied('Keep at least one kind of asset.');
        }

        $before = $this->kinds();
        $this->settings->set(self::KINDS_SETTING, $kinds, $actor);
        $this->audit->record('hr_asset_kinds_saved', $actor, 'setting', self::KINDS_SETTING, ['kinds' => $before], ['kinds' => $kinds]);
    }

    /**
     * The assets of the companies and branches this person looks after.
     *
     * @return Builder<HrAsset>
     */
    public function query(User $actor): Builder
    {
        return $this->access->managed($actor)->constrainByCompany(HrAsset::query());
    }

    /**
     * Adds an asset to stock.
     *
     * @param  array{company_id: int, kind: string, tag: string, serial?: string|null, description?: string|null, value?: string|float|null, currency?: string|null, condition?: string|null}  $input
     */
    public function add(array $input, User $actor): HrAsset
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeCompany($actor, (int) $input['company_id']);

        $asset = new HrAsset(['company_id' => (int) $input['company_id'], 'status' => HrAsset::IN_STOCK, 'created_by' => $actor->id]);
        $this->fill($asset, $input);

        return DB::transaction(function () use ($asset, $actor, $input): HrAsset {
            $asset->save();
            $this->event($asset, 'added', null, LeaveDesk::today()->toDateString(), $input['condition'] ?? null, null, $actor);
            $this->audit->record('hr_asset_added', $actor, 'hr_asset', $asset->id, null, $this->facts($asset));

            return $asset;
        });
    }

    /**
     * Changes what is recorded about an asset: its kind, tag, serial, description and value.
     *
     * @param  array<string, mixed>  $input
     */
    public function change(HrAsset $asset, array $input, User $actor): HrAsset
    {
        $this->authorizeAsset($asset, $actor);
        $before = $this->facts($asset);
        $this->fill($asset, $input);
        $asset->save();
        $this->audit->record('hr_asset_changed', $actor, 'hr_asset', $asset->id, $before, $this->facts($asset));

        return $asset;
    }

    /** Issues an asset in stock to a person HR looks after. */
    public function issue(HrAsset $asset, User $person, string $on, ?string $condition, ?string $note, User $actor): HrAsset
    {
        $this->authorizeAsset($asset, $actor);
        $this->access->authorizePerson($actor, $person);

        if (! $person->is_active || $person->role?->isMachine()) {
            throw new LeaveDenied('Issue assets to an active member of staff.');
        }

        return DB::transaction(function () use ($asset, $person, $on, $condition, $note, $actor): HrAsset {
            $asset = HrAsset::query()->lockForUpdate()->findOrFail($asset->id);

            if ($asset->status !== HrAsset::IN_STOCK) {
                throw new LeaveDenied($asset->tag.' is '.lcfirst($asset->statusLabel()).', so it cannot be issued. Take it back first.');
            }

            $asset->update(['status' => HrAsset::ISSUED, 'holder_id' => $person->id, 'issued_on' => $on, 'condition' => $condition]);
            $this->event($asset, 'issued', $person->id, $on, $condition, $note, $actor);
            $this->audit->record('hr_asset_issued', $actor, 'hr_asset', $asset->id, null, ['holder_id' => $person->id, 'on' => $on, 'condition' => $condition]);

            return $asset;
        });
    }

    /** Takes an issued asset back into stock. Someone else in HR records one the actor holds themselves. */
    public function takeBack(HrAsset $asset, string $on, ?string $condition, ?string $note, User $actor): HrAsset
    {
        $this->authorizeAsset($asset, $actor);

        return DB::transaction(function () use ($asset, $on, $condition, $note, $actor): HrAsset {
            $asset = HrAsset::query()->lockForUpdate()->findOrFail($asset->id);

            if ($asset->status !== HrAsset::ISSUED) {
                throw new LeaveDenied($asset->tag.' is not issued to anyone.');
            }

            if ($asset->holder_id === $actor->id) {
                throw new LeaveDenied('You hold '.$asset->tag.', so someone else in HR records it returned.');
            }

            $holder = $asset->holder_id;
            $asset->update(['status' => HrAsset::IN_STOCK, 'holder_id' => null, 'issued_on' => null, 'condition' => $condition]);
            $this->event($asset, 'returned', $holder, $on, $condition, $note, $actor);
            $this->audit->record('hr_asset_returned', $actor, 'hr_asset', $asset->id, ['holder_id' => $holder], ['on' => $on, 'condition' => $condition]);

            return $asset;
        });
    }

    /**
     * Records an asset lost or written off, with the reason. Whoever held it no longer does. Someone else in HR records
     * one the actor holds themselves.
     */
    public function writeOff(HrAsset $asset, string $outcome, string $on, string $reason, User $actor): HrAsset
    {
        $this->authorizeAsset($asset, $actor);

        if (! in_array($outcome, [HrAsset::LOST, HrAsset::WRITTEN_OFF], true)) {
            throw new LeaveDenied('Choose lost or written off.');
        }

        return DB::transaction(function () use ($asset, $outcome, $on, $reason, $actor): HrAsset {
            $asset = HrAsset::query()->lockForUpdate()->findOrFail($asset->id);

            if ($asset->status === HrAsset::WRITTEN_OFF || $asset->status === $outcome) {
                throw new LeaveDenied($asset->tag.' is already '.lcfirst($asset->statusLabel()).'.');
            }

            if ($asset->holder_id === $actor->id) {
                throw new LeaveDenied('You hold '.$asset->tag.', so someone else in HR records it lost or written off.');
            }

            $holder = $asset->holder_id;
            $asset->update(['status' => $outcome, 'holder_id' => null]);
            $this->event($asset, $outcome, $holder, $on, null, $reason, $actor);
            $this->audit->record('hr_asset_'.$outcome, $actor, 'hr_asset', $asset->id, ['holder_id' => $holder], ['on' => $on, 'reason' => $reason]);

            return $asset;
        });
    }

    /**
     * What a person holds now, by kind and tag.
     *
     * @return Collection<int, HrAsset>
     */
    public function heldBy(User|int $person): Collection
    {
        return HrAsset::query()
            ->where('holder_id', $person instanceof User ? $person->id : $person)
            ->where('status', HrAsset::ISSUED)
            ->orderBy('kind')
            ->orderBy('tag')
            ->get();
    }

    /**
     * Narrows a query of assets to those still held by people who have left or are leaving: a last working day on
     * their file, or a disabled account.
     *
     * @param  Builder<HrAsset>  $assets
     * @return Builder<HrAsset>
     */
    public function heldByLeavers(Builder $assets): Builder
    {
        return $assets->where('status', HrAsset::ISSUED)->whereIn('holder_id', fn ($holders) => $holders
            ->select('users.id')
            ->from('users')
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->where(fn ($leaving) => $leaving->where('users.is_active', false)->orWhereNotNull('employee_profiles.left_on')));
    }

    /**
     * Refuses to clear an exit while the leaver still holds assets, unless HR recorded an override for it.
     *
     * @throws LeaveDenied
     */
    public function assertCleared(HrSeparation $separation): void
    {
        if ($separation->asset_override_at !== null) {
            return;
        }

        $held = $this->heldBy($separation->user_id);

        if ($held->isNotEmpty()) {
            throw new LeaveDenied(($separation->user?->name ?? 'The leaver').' still holds '.$held->count().' company '.($held->count() === 1 ? 'asset' : 'assets').': '
                .$held->map(fn (HrAsset $asset): string => $asset->kind.' '.$asset->tag)->implode(', ')
                .'. Record '.($held->count() === 1 ? 'it' : 'them').' returned or written off on Assets, or record an override with a reason on this page.');
        }
    }

    /** HR who looks after the leaver clears their exit although they still hold assets, saying why. */
    public function override(HrSeparation $separation, string $reason, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $person = $separation->user()->firstOrFail();
        $this->access->authorizePerson($actor, $person);

        if ($actor->id === $person->id) {
            throw new LeaveDenied('Someone else in HR records this for your own exit.');
        }

        $held = $this->heldBy($person);

        if ($held->isEmpty()) {
            throw new LeaveDenied($person->name.' holds no company assets, so there is nothing to override.');
        }

        $separation->update(['asset_override_reason' => $reason, 'asset_override_by' => $actor->id, 'asset_override_at' => now()]);
        $this->audit->record('hr_exit_asset_override', $actor, 'hr_separation', $separation->id, null, [
            'user_id' => $person->id,
            'reason' => $reason,
            'assets' => $held->map(fn (HrAsset $asset): string => $asset->kind.' '.$asset->tag)->all(),
        ]);
    }

    private function authorizeAsset(HrAsset $asset, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeCompany($actor, $asset->company_id);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function fill(HrAsset $asset, array $input): void
    {
        $kind = array_key_exists('kind', $input) ? trim((string) $input['kind']) : $asset->kind;

        if ($kind !== $asset->kind && ! in_array($kind, $this->kinds(), true)) {
            throw new LeaveDenied('Choose a kind of asset from the list.');
        }

        $tag = array_key_exists('tag', $input) ? mb_strtoupper(trim((string) $input['tag'])) : $asset->tag;

        if ($tag === '') {
            throw new LeaveDenied('Give the asset its tag or serial number.');
        }

        $taken = HrAsset::query()->where('company_id', $asset->company_id)->where('tag', $tag)
            ->when($asset->exists, fn ($query) => $query->whereKeyNot($asset->id))
            ->exists();

        if ($taken) {
            throw new LeaveDenied('Another asset of that company already has the tag '.$tag.'.');
        }

        $asset->kind = $kind;
        $asset->tag = $tag;

        foreach (['serial', 'description'] as $field) {
            if (array_key_exists($field, $input)) {
                $asset->{$field} = filled($input[$field]) ? trim((string) $input[$field]) : null;
            }
        }

        if (array_key_exists('value', $input)) {
            $asset->value = filled($input['value']) ? number_format((float) $input['value'], 2, '.', '') : null;
            $asset->currency = filled($input['value']) ? strtoupper((string) (($input['currency'] ?? null) ?: 'USD')) : null;
        }

        if (! $asset->exists && array_key_exists('condition', $input)) {
            $asset->condition = $input['condition'] ?: null;
        }
    }

    private function event(HrAsset $asset, string $event, ?int $userId, string $on, ?string $condition, ?string $note, User $actor): void
    {
        HrAssetEvent::query()->create([
            'asset_id' => $asset->id,
            'event' => $event,
            'user_id' => $userId,
            'happened_on' => $on,
            'condition' => $condition ?: null,
            'note' => $note === null || $note === '' ? null : mb_substr($note, 0, 300),
            'actor_id' => $actor->id,
        ]);
    }

    /**
     * What the audit log keeps about an asset. Its value is HR's, so it stays out of the log.
     *
     * @return array<string, mixed>
     */
    private function facts(HrAsset $asset): array
    {
        return [...$asset->only(['company_id', 'kind', 'tag', 'serial', 'description', 'status', 'holder_id']), 'has_value' => $asset->value !== null];
    }
}
