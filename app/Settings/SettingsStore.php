<?php

namespace App\Settings;

use App\Audit\AuditLogger;
use App\Models\Setting;
use App\Models\User;
use App\Security\DataVault;
use LogicException;

/**
 * Application settings. Secret values are vault-encrypted, never returned by get(), and never written to the audit log.
 */
final class SettingsStore
{
    public function __construct(
        private readonly DataVault $vault,
        private readonly AuditLogger $audit,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $setting = Setting::query()->where('key', $key)->first();

        if ($setting === null || $setting->value === null) {
            return $default;
        }

        if ($setting->is_secret) {
            throw new LogicException("Setting [{$key}] is secret; use getSecret() in server-side code only.");
        }

        return json_decode($setting->value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function set(string $key, mixed $value, ?User $actor = null): void
    {
        $setting = Setting::query()->firstOrNew(['key' => $key]);

        if ($setting->exists && $setting->is_secret) {
            throw new LogicException("Setting [{$key}] is secret; use setSecret().");
        }

        $before = $setting->exists && $setting->value !== null
            ? json_decode($setting->value, true, 512, JSON_THROW_ON_ERROR)
            : null;

        $setting->fill([
            'value' => json_encode($value, JSON_THROW_ON_ERROR),
            'is_secret' => false,
            'updated_by' => $actor?->id,
        ])->save();

        $this->audit->record('setting_changed', $actor, 'setting', $key, ['value' => $before], ['value' => $value]);
    }

    public function getSecret(string $key): ?string
    {
        $setting = Setting::query()->where('key', $key)->first();

        if ($setting === null || $setting->value === null) {
            return null;
        }

        if (! $setting->is_secret) {
            throw new LogicException("Setting [{$key}] is not secret.");
        }

        return $this->vault->decrypt($setting->value);
    }

    public function setSecret(string $key, ?string $value, ?User $actor = null): void
    {
        $setting = Setting::query()->firstOrNew(['key' => $key]);

        if ($setting->exists && ! $setting->is_secret) {
            throw new LogicException("Setting [{$key}] is not secret.");
        }

        $setting->fill([
            'value' => $value === null || $value === '' ? null : $this->vault->encrypt($value),
            'is_secret' => true,
            'updated_by' => $actor?->id,
        ])->save();

        $this->audit->record('setting_secret_changed', $actor, 'setting', $key, context: ['is_set' => $setting->value !== null]);
    }

    public function hasSecret(string $key): bool
    {
        return Setting::query()->where('key', $key)->where('is_secret', true)->whereNotNull('value')->exists();
    }
}
