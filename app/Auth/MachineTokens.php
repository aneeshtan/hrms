<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\MachineApiToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Issues and resolves hashed, expiring machine tokens for a machine that posts to this system without a person
 * signing in. The plain token is shown once. Ability attendance_import posts the door scanner's Daily report
 * (App\Hr\Attendance\AttendanceImports).
 */
final class MachineTokens
{
    public const ABILITY_ATTENDANCE_IMPORT = 'attendance_import';

    /** Scopes a machine token may be given. Nothing outside this list can be issued. */
    public const ABILITIES = [
        self::ABILITY_ATTENDANCE_IMPORT => 'Push door scanner attendance files',
    ];

    public const TOKEN_BYTES = 32;

    public const MAX_DAYS = 365;

    /** The service account machine tokens act as when none is named. */
    public const DEFAULT_SERVICE_EMAIL = 'machine-service@example.invalid';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $abilities  A non-empty subset of ABILITIES.
     * @return array{token: MachineApiToken, plain: string, user: User}
     */
    public function issue(string $name, int $days, array $abilities, ?User $actor = null, ?string $serviceEmail = null): array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('Choose between 1 and '.self::MAX_DAYS.' days.');
        }

        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            throw new InvalidArgumentException('Give the token a short name.');
        }

        $abilities = array_values(array_unique($abilities));
        if ($abilities === [] || array_diff($abilities, array_keys(self::ABILITIES)) !== []) {
            throw new InvalidArgumentException('Choose at least one allowed access scope.');
        }

        return DB::transaction(function () use ($name, $days, $abilities, $actor, $serviceEmail): array {
            $user = $this->serviceUser($serviceEmail);
            $plain = Str::random(self::TOKEN_BYTES * 2);
            $token = MachineApiToken::query()->create([
                'name' => $name,
                'token_hash' => hash('sha256', $plain),
                'token_prefix' => substr($plain, 0, 8),
                'user_id' => $user->id,
                'abilities' => $abilities,
                'expires_at' => now()->addDays($days),
                'created_by' => $actor?->id,
            ]);

            $this->audit->record('machine_api_token_issued', $actor, 'machine_api_token', $token->id, null, [
                'name' => $name,
                'user_id' => $user->id,
                'abilities' => $abilities,
                'expires_at' => $token->expires_at->toIso8601String(),
            ]);

            return ['token' => $token, 'plain' => $plain, 'user' => $user];
        });
    }

    /**
     * Tokens held by the machine service accounts, newest first.
     *
     * @return Collection<int, MachineApiToken>
     */
    public function serviceTokens(): Collection
    {
        return MachineApiToken::query()
            ->with('creator:id,name')
            ->whereHas('user', fn ($query) => $query->where('role', Role::MachineService->value))
            ->latest('id')
            ->limit(50)
            ->get();
    }

    public function resolve(string $plain, string $ability): ?User
    {
        return $this->resolveToken($plain, $ability)?->user;
    }

    /**
     * The active token for a plain value and ability, with its active user loaded. Callers that must know which token
     * acted use this; the plain value is never stored or logged.
     */
    public function resolveToken(string $plain, string $ability): ?MachineApiToken
    {
        if ($plain === '' || strlen($plain) < 16) {
            return null;
        }

        $token = MachineApiToken::query()->with('user')->where('token_hash', hash('sha256', $plain))->first();
        if (! $token instanceof MachineApiToken || ! $token->isActive() || ! $token->can($ability)) {
            return null;
        }

        $user = $token->user;
        if (! $user instanceof User || ! $user->is_active) {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $token;
    }

    public function revoke(MachineApiToken $token, ?User $actor = null): void
    {
        if ($token->revoked_at !== null) {
            return;
        }

        $token->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('machine_api_token_revoked', $actor, 'machine_api_token', $token->id, null, [
            'name' => $token->name,
        ]);
    }

    private function serviceUser(?string $email): User
    {
        $email = Str::lower(trim((string) ($email ?: self::DEFAULT_SERVICE_EMAIL)));
        $existing = User::query()->where('email', $email)->first();
        if ($existing instanceof User) {
            if ($existing->role !== Role::MachineService) {
                throw new InvalidArgumentException('The service account must use the machine service role.');
            }

            return $existing;
        }

        return User::query()->create([
            'name' => 'Machine service',
            'email' => $email,
            'password' => Str::random(40),
            'role' => Role::MachineService,
            'is_active' => true,
        ]);
    }
}
