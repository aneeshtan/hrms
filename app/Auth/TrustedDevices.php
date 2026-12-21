<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Remembers a browser after a real authenticator check so later visits can skip that step.
 *
 * The password is still required every time. The cookie is an expiring secret stored only as a hash.
 * An office address can renew a browser that was already trusted. The address alone never skips the authenticator.
 * A recovery code or a new account setup forgets every remembered browser for that person.
 */
final class TrustedDevices
{
    public const MAX_TRUST_DAYS = 90;

    public const MAX_OFFICE_TRUST_DAYS = 365;

    public const MAX_OFFICE_CEILING_DAYS = 365;

    private const MAX_ACTIVE = 8;

    private const MIN_TOKEN_LENGTH = 32;

    public function __construct(
        private readonly OfficeNetwork $office,
        private readonly AuditLogger $audit,
    ) {}

    public function lifetimeDays(bool $onOfficeNetwork): int
    {
        if (! $onOfficeNetwork) {
            return $this->boundedDays('hr.auth.trusted_device_days', 30, self::MAX_TRUST_DAYS);
        }

        return min(
            $this->boundedDays('hr.auth.office_trusted_device_days', 90, self::MAX_OFFICE_TRUST_DAYS),
            $this->ceilingDays(),
        );
    }

    public function findUsable(User $user, Request $request): ?TrustedDevice
    {
        $plain = (string) $request->cookie($this->cookieName());

        if (strlen($plain) < self::MIN_TOKEN_LENGTH) {
            return null;
        }

        $device = TrustedDevice::query()
            ->whereBelongsTo($user)
            ->where('token_hash', hash('sha256', $plain))
            ->whereNull('revoked_at')
            ->first();

        if (! $device instanceof TrustedDevice || ! $this->isCurrentlyTrusted($device, $request)) {
            return null;
        }

        return $device;
    }

    /**
     * Records a use and, on a listed office address, renews the browser up to one year from when it was trusted.
     */
    public function touch(TrustedDevice $device, Request $request): Cookie
    {
        $expiresAt = $device->expires_at;

        if ($this->office->contains($request->ip())) {
            $renewedUntil = now()->addDays($this->lifetimeDays(true));
            $ceiling = $device->created_at?->copy()->addDays($this->ceilingDays()) ?? $renewedUntil;
            $expiresAt = $renewedUntil->lessThan($ceiling) ? $renewedUntil : $ceiling;
        }

        $device->forceFill([
            'expires_at' => $expiresAt,
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ])->save();

        return $this->makeCookie((string) $request->cookie($this->cookieName()), $device->expires_at);
    }

    public function remember(User $user, Request $request): Cookie
    {
        $plain = Str::random(64);
        $onOfficeNetwork = $this->office->contains($request->ip());
        $expiresAt = now()->addDays($this->lifetimeDays($onOfficeNetwork));

        $device = DB::transaction(function () use ($user, $request, $plain, $onOfficeNetwork, $expiresAt): TrustedDevice {
            $this->makeRoom($user);

            $created = TrustedDevice::query()->create([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plain),
                'expires_at' => $expiresAt,
                'last_used_ip' => $request->ip(),
            ]);

            $this->audit->record('trusted_device_remembered', $user, 'trusted_device', $created->id, context: [
                'expires_at' => $expiresAt->toIso8601String(),
                'office_network' => $onOfficeNetwork,
            ]);

            return $created;
        });

        return $this->makeCookie($plain, $device->expires_at);
    }

    public function revokeAll(User $user): int
    {
        $count = TrustedDevice::query()
            ->whereBelongsTo($user)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        if ($count > 0) {
            $this->audit->record('trusted_devices_revoked', $user, 'user', $user->id, context: [
                'count' => $count,
            ]);
        }

        return $count;
    }

    public function forgetCookie(): Cookie
    {
        return cookie()->forget($this->cookieName(), '/');
    }

    private function isCurrentlyTrusted(TrustedDevice $device, Request $request): bool
    {
        if ($device->expires_at->isFuture()) {
            return true;
        }

        if (! $this->office->contains($request->ip())) {
            return false;
        }

        $trustedUntil = $device->created_at?->copy()->addDays($this->ceilingDays());

        return $trustedUntil !== null && $trustedUntil->isFuture();
    }

    private function makeRoom(User $user): void
    {
        $active = TrustedDevice::query()
            ->whereBelongsTo($user)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->get();

        $overflow = $active->count() - (self::MAX_ACTIVE - 1);

        if ($overflow <= 0) {
            return;
        }

        foreach ($active->take($overflow) as $device) {
            $device->forceFill(['revoked_at' => now()])->save();
        }
    }

    private function ceilingDays(): int
    {
        return $this->boundedDays('hr.auth.office_trust_ceiling_days', 365, self::MAX_OFFICE_CEILING_DAYS);
    }

    private function boundedDays(string $key, int $fallback, int $maximum): int
    {
        return max(1, min($maximum, (int) config($key, $fallback)));
    }

    private function cookieName(): string
    {
        return (string) config('hr.auth.trusted_device_cookie');
    }

    private function makeCookie(string $plain, \DateTimeInterface $expiresAt): Cookie
    {
        return cookie()->make(
            name: $this->cookieName(),
            value: $plain,
            minutes: $this->minutesUntil($expiresAt),
            path: '/',
            domain: null,
            secure: null,
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );
    }

    private function minutesUntil(\DateTimeInterface $expiresAt): int
    {
        $minutes = (int) ceil(now()->diffInMinutes($expiresAt, absolute: true));

        return max(1, $minutes);
    }
}
