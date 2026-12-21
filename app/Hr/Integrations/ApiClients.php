<?php

namespace App\Hr\Integrations;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The HR API's clients: a payroll provider, an ERP or an identity system. HR for the whole group (or an administrator)
 * creates one with a name, what it may do (its scopes) and whose data it reaches (the whole group, one country, or one
 * company with its branches). The token is shown once and kept only as a SHA-256 hash: a token is found by its hash,
 * and the stored hash is compared again in constant time. Rotating gives a new token and the old one stops at once;
 * revoking stops the client for good. Every use records the time and address, and every change is in the audit log,
 * without the token.
 *
 * Pay is never sent through the people endpoints; the payroll inputs of a checked run go only to a client holding
 * read:payroll-inputs.
 */
final class ApiClients
{
    public const READ_PEOPLE = 'read:people';

    public const READ_ORGANISATION = 'read:organisation';

    public const READ_LEAVE = 'read:leave';

    public const READ_ATTENDANCE = 'read:attendance';

    public const WRITE_ATTENDANCE = 'write:attendance';

    public const READ_PAYROLL_INPUTS = 'read:payroll-inputs';

    public const READ_MOVEMENTS = 'read:movements';

    /** What a client may be allowed to do, as the page shows it. */
    public const SCOPES = [
        self::READ_PEOPLE => 'Read people and their job details (never pay)',
        self::READ_ORGANISATION => 'Read countries, companies, branches and departments',
        self::READ_LEAVE => 'Read leave requests and balances',
        self::READ_ATTENDANCE => 'Read attendance days',
        self::WRITE_ATTENDANCE => 'Send clock-in and clock-out punches',
        self::READ_MOVEMENTS => 'Read joiners, leavers and transfers',
        self::READ_PAYROLL_INPUTS => 'Read the payroll inputs of checked payroll runs, pay included',
    ];

    /** The start of every token, so a leaked one is easy to recognise in a scan. */
    public const TOKEN_START = 'hrk_';

    public const TOKEN_LENGTH = 48;

    public const MAX_DAYS = 730;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrScopes $scopes,
    ) {}

    /**
     * @param  list<string>  $scopes  A non-empty subset of SCOPES.
     * @param  array{level: string, country?: string|null, company_id?: int|null}  $limit
     * @param  int|null  $days  How long the token works; null for no end date.
     * @return array{client: HrApiClient, plain: string}
     */
    public function create(string $name, array $scopes, array $limit, ?int $days, User $actor): array
    {
        $name = self::cleanName($name);
        $scopes = self::cleanScopes($scopes);
        $limit = self::cleanLimit($limit);

        if ($days !== null && ($days < 1 || $days > self::MAX_DAYS)) {
            throw new InvalidArgumentException('Choose between 1 and '.self::MAX_DAYS.' days, or no end date.');
        }

        $this->assertMayGrantPay($actor, $scopes, $limit['level'], $limit['country'], $limit['company_id']);

        return DB::transaction(function () use ($name, $scopes, $limit, $days, $actor): array {
            $plain = self::newToken();
            $client = new HrApiClient([
                'name' => $name,
                'scopes' => $scopes,
                'data_level' => $limit['level'],
                'data_country' => $limit['country'],
                'data_company_id' => $limit['company_id'],
                'expires_at' => $days === null ? null : now()->addDays($days),
                'created_by' => $actor->id,
            ]);
            $client->forceFill(['token_hash' => hash('sha256', $plain), 'token_prefix' => substr($plain, 0, 12)])->save();

            $this->audit->record('hr_api_client_created', $actor, 'hr_api_client', $client->id, null, $this->facts($client));

            return ['client' => $client, 'plain' => $plain];
        });
    }

    /** A new token for the client; the old one stops working at once. A revoked client cannot be rotated. */
    public function rotate(HrApiClient $client, User $actor): string
    {
        if ($client->revoked_at !== null) {
            throw new InvalidArgumentException('This client was revoked. Create a new one instead.');
        }

        $this->assertMayGrantPay($actor, $client->scopes ?? [], $client->data_level, $client->data_country, $client->data_company_id);

        $plain = self::newToken();
        $before = ['prefix' => $client->token_prefix];
        $client->forceFill(['token_hash' => hash('sha256', $plain), 'token_prefix' => substr($plain, 0, 12), 'rotated_at' => now()])->save();
        $this->audit->record('hr_api_client_rotated', $actor, 'hr_api_client', $client->id, $before, ['prefix' => $client->token_prefix, 'name' => $client->name]);

        return $plain;
    }

    public function revoke(HrApiClient $client, User $actor): void
    {
        if ($client->revoked_at !== null) {
            return;
        }

        $client->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('hr_api_client_revoked', $actor, 'hr_api_client', $client->id, null, ['name' => $client->name, 'prefix' => $client->token_prefix]);
    }

    /**
     * The active client a presented token belongs to, or null. The token is looked up by its hash and the stored hash
     * is compared once more in constant time, so nothing about a wrong token leaks through timing. The use is recorded
     * at most once a minute, so a busy client does not write on every call.
     */
    public function resolve(string $plain, ?string $ip): ?HrApiClient
    {
        if (strlen($plain) !== strlen(self::TOKEN_START) + self::TOKEN_LENGTH || ! str_starts_with($plain, self::TOKEN_START)) {
            return null;
        }

        $hash = hash('sha256', $plain);
        $client = HrApiClient::query()->where('token_hash', $hash)->first();

        if (! $client instanceof HrApiClient || ! hash_equals($client->token_hash, $hash) || ! $client->isActive()) {
            return null;
        }

        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute()) || $client->last_used_ip !== $ip) {
            $client->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip === null ? null : mb_substr($ip, 0, 45)])->saveQuietly();
        }

        return $client;
    }

    /** Whose data the client reaches. */
    public function dataScope(HrApiClient $client): Scope
    {
        return $this->scopes->ofLimit($client->data_level, $client->data_country, $client->data_company_id);
    }

    /**
     * Payroll inputs carry pay, so only someone who sees the pay of every company the client reaches may give a client
     * that permission, or a new token for one.
     *
     * @param  list<string>  $scopes
     */
    private function assertMayGrantPay(User $actor, array $scopes, string $level, ?string $country, ?int $companyId): void
    {
        if (! in_array(self::READ_PAYROLL_INPUTS, $scopes, true)) {
            return;
        }

        $pay = $this->scopes->pay($actor);
        $reach = $this->scopes->ofLimit($level, $country, $companyId);
        $covered = $pay->isAll() || (! $reach->isAll() && array_diff($reach->companyIds, $pay->companyIds) === []);

        if (! $covered) {
            throw new InvalidArgumentException('Only someone who sees pay for every company this client reaches can give it the payroll inputs permission.');
        }
    }

    /** What the page shows for a client's data scope. */
    public static function limitLabel(string $level, ?string $country, ?HrCompany $company): string
    {
        return match ($level) {
            HrAccessGrant::GROUP => 'Whole group',
            HrAccessGrant::COUNTRY => 'Country '.($country ?? '?'),
            HrAccessGrant::COMPANY => ($company?->name ?? 'A removed company').' and its branches',
            default => 'Nothing',
        };
    }

    /**
     * A data limit as the forms send it, checked: a level, and the country or company it names.
     *
     * @param  array{level: string, country?: string|null, company_id?: int|null}  $limit
     * @return array{level: string, country: string|null, company_id: int|null}
     */
    public static function cleanLimit(array $limit): array
    {
        $level = (string) ($limit['level'] ?? '');

        if ($level === HrAccessGrant::GROUP) {
            return ['level' => $level, 'country' => null, 'company_id' => null];
        }

        if ($level === HrAccessGrant::COUNTRY) {
            $country = strtoupper(trim((string) ($limit['country'] ?? '')));

            if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || ! HrCompany::query()->where('country', $country)->exists()) {
                throw new InvalidArgumentException('Choose a country the group has a company in.');
            }

            return ['level' => $level, 'country' => $country, 'company_id' => null];
        }

        if ($level === HrAccessGrant::COMPANY) {
            $companyId = (int) ($limit['company_id'] ?? 0);

            if (! HrCompany::query()->whereKey($companyId)->exists()) {
                throw new InvalidArgumentException('Choose a company or branch.');
            }

            return ['level' => $level, 'country' => null, 'company_id' => $companyId];
        }

        throw new InvalidArgumentException('Choose whose data it reaches.');
    }

    /** The audit facts of a client: never its token or hash. @return array<string, mixed> */
    private function facts(HrApiClient $client): array
    {
        return [
            'name' => $client->name,
            'prefix' => $client->token_prefix,
            'scopes' => $client->scopes,
            'data_level' => $client->data_level,
            'data_country' => $client->data_country,
            'data_company_id' => $client->data_company_id,
            'expires_at' => $client->expires_at?->toIso8601String(),
        ];
    }

    private static function newToken(): string
    {
        return self::TOKEN_START.Str::random(self::TOKEN_LENGTH);
    }

    private static function cleanName(string $name): string
    {
        $name = mb_substr(trim($name), 0, 120);

        if ($name === '') {
            throw new InvalidArgumentException('Give the client a short name.');
        }

        return $name;
    }

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    private static function cleanScopes(array $scopes): array
    {
        $scopes = array_values(array_unique(array_map('strval', $scopes)));

        if ($scopes === [] || array_diff($scopes, array_keys(self::SCOPES)) !== []) {
            throw new InvalidArgumentException('Choose at least one of the listed permissions.');
        }

        return $scopes;
    }
}
