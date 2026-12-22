<?php

namespace App\Edition;

use App\Auth\Role;
use App\Auth\TwoFactorAttempts;
use App\Demo\HrmsDemo;
use App\Hr\Access\HrScopes;
use App\Models\HrAccessGrant;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The security controls of this install as a client's security reviewer asks about them, read from the running
 * configuration, never typed in: how sign-in is protected, what is encrypted at rest, where the data lives and who
 * holds the widest access. What the app cannot know (the hosting region) is shown only as the operator stated it in
 * config, or as not stated. Nothing here claims a certification, and no key, secret or password is ever read out:
 * only whether one is set and the name of the data key in use. In the demonstration (HrmsDemo) the key's name and the
 * hosting region are replaced with placeholders, so nothing of the live install shows there.
 *
 * @phpstan-type Control array{label: string, value: string}
 */
final class SecurityControls
{
    /** Tables of the People area and the accounts, whose encrypted columns the HR edition lists. */
    private const HR_TABLE_PREFIXES = ['users', 'settings', 'employee_', 'hr_'];

    public function __construct(private readonly HrScopes $scopes) {}

    /**
     * How a person signs in and stays signed in.
     *
     * @return list<Control>
     */
    public function signIn(Request $request): array
    {
        $login = $this->limits('login', $request);
        $code = $this->limits('two-factor', $request);
        $officeAddresses = count((array) config('hr.auth.office_ips'));

        return [
            ['label' => 'Two-factor sign-in', 'value' => 'Required for every account: a password and a code from an authenticator app. It cannot be turned off.'],
            ['label' => 'Recovery codes', 'value' => (int) config('hr.auth.recovery_code_count').' one-time codes per person, for a lost phone.'],
            ['label' => 'Passwords', 'value' => 'At least '.(int) config('hr.auth.password_min_length').' characters.'.(config('hr.auth.check_breached_passwords') ? ' Checked against the Have I Been Pwned list of breached passwords (only the first 5 characters of a hash of the password leave the server).' : ' Not checked against breached-password lists.').' Stored only as a one-way hash.'],
            ['label' => 'Failed sign-ins', 'value' => ($login === [] ? 'Not limited.' : implode(' ', array_map(fn (Limit $limit): string => $this->describeLimit($limit, 'password attempts', $request), $login)))],
            ['label' => 'Wrong authenticator codes', 'value' => ($code === [] ? '' : implode(' ', array_map(fn (Limit $limit): string => $this->describeLimit($limit, 'code attempts', $request), $code)).' ').'After '.TwoFactorAttempts::MAX_FAILURES.' wrong codes in 24 hours the account cannot sign in with a code until those 24 hours are over.'],
            ['label' => 'New accounts', 'value' => 'No password is ever sent. A person gets a one-time setup link that expires after '.(int) config('hr.auth.setup_link_hours').' hours and sets their own password and authenticator.'],
            ['label' => 'Idle sign-out', 'value' => 'After '.$this->minutes((int) config('session.lifetime')).' without activity.'],
            ['label' => 'Longest session', 'value' => 'Signed out '.$this->minutes((int) config('hr.auth.absolute_session_minutes')).' after signing in, whatever the activity.'],
            ['label' => 'Remembered browsers', 'value' => 'A browser that passed the authenticator may skip it for '.(int) config('hr.auth.trusted_device_days').' days; the password is still asked.'.($officeAddresses > 0 ? ' '.$officeAddresses.' office '.Str::plural('address', $officeAddresses).' renew it for up to '.(int) config('hr.auth.office_trusted_device_days').' days.' : '')],
            ['label' => 'Session cookie', 'value' => implode(', ', array_filter([
                config('session.secure') ? 'sent only over HTTPS' : 'NOT limited to HTTPS',
                config('session.http_only') ? 'hidden from page scripts' : 'readable by page scripts',
                'SameSite '.(string) config('session.same_site'),
                config('session.encrypt') ? 'session data encrypted' : 'session data NOT encrypted',
            ])).'.'],
        ];
    }

    /**
     * What is encrypted at rest, and how.
     *
     * @return array{controls: list<Control>, columns: array<string, list<string>>}
     */
    public function encryption(): array
    {
        $columns = array_filter(
            (array) config('hr.vaulted_columns'),
            fn (string $table): bool => collect(self::HR_TABLE_PREFIXES)->contains(fn (string $prefix): bool => $table === $prefix || (str_ends_with($prefix, '_') && str_starts_with($table, $prefix))),
            ARRAY_FILTER_USE_KEY,
        );
        $keyCount = count(array_filter(explode(',', (string) config('hr.data_keys'))));
        $keyName = HrmsDemo::active() ? 'hidden in the demonstration' : '"'.((string) config('hr.data_key_id') ?: 'none').'"';

        return [
            'controls' => [
                ['label' => 'Sensitive fields', 'value' => 'Encrypted in the database with AES-256-GCM, using data keys kept outside the database. '.count($columns).' tables have encrypted columns (listed below). Key in use: '.$keyName.', '.$keyCount.' '.Str::plural('key', $keyCount).' on file. Old keys are retired with hr:data-key:rotate.'],
                ['label' => 'Authenticator secrets', 'value' => 'Encrypted with the data keys, like the fields below.'],
                ['label' => 'Database backups', 'value' => trim((string) config('hr.backup_key')) !== '' ? 'Encrypted with their own key before any copy leaves the server.' : 'No backup key is set: backups are not encrypted by the app and are not sent off the server.'],
                ['label' => 'Uploaded files', 'value' => 'Scans, CVs and receipts are kept on the server\'s private disk under random names and served only after a permission check. The app does not encrypt the files themselves: that is the server disk\'s encryption, set up by the host.'],
            ],
            'columns' => array_map(fn (array $list): array => array_values(array_map('strval', $list)), $columns),
        ];
    }

    /**
     * Where the data lives, as far as the app can tell.
     *
     * @return list<Control>
     */
    public function hosting(): array
    {
        $url = (string) config('app.url');
        $region = trim((string) config('hr.hosting_region'));
        $regionText = match (true) {
            HrmsDemo::active() => 'Not shown: this is a demonstration with sample people only.',
            $region !== '' => $region.' (as stated by the operator)',
            default => 'Not stated by the operator (HR_HOSTING_REGION). The app cannot see where its server is.',
        };

        return [
            ['label' => 'Address', 'value' => $url === '' ? 'Not set' : $url],
            ['label' => 'Server name', 'value' => (string) (parse_url($url, PHP_URL_HOST) ?: 'Not set')],
            ['label' => 'Hosting region', 'value' => $regionText],
            ['label' => 'Database', 'value' => 'One database for this client alone ('.(string) config('database.connections.'.config('database.default').'.driver').'). No other client\'s data is in it.'],
            ['label' => 'Outside services', 'value' => 'HR data is not sent to any outside service by the app. Data leaves only through API clients and webhooks an administrator or group HR sets up on Integrations, and as email to staff.'],
        ];
    }

    /**
     * Who holds the widest access.
     *
     * @return array{administrators: int, group_hr: int, other_hr: int, viewers: int, pending_setup: int}
     */
    public function access(): array
    {
        $administrators = User::query()->where('role', Role::Administrator->value)->where('is_active', true)->get();
        $hr = $this->scopes->hrPeopleFor(null, true)->reject(fn (User $user): bool => $user->role === Role::Administrator);
        $groupHr = $hr->filter(fn (User $user): bool => $this->scopes->managed($user)->isAll());
        $viewers = HrAccessGrant::query()->where('capability', HrAccessGrant::VIEWER)->whereHas('user', fn ($users) => $users->where('is_active', true))->distinct()->count('user_id');

        return [
            'administrators' => $administrators->count(),
            'group_hr' => $groupHr->count(),
            'other_hr' => $hr->count() - $groupHr->count(),
            'viewers' => $viewers,
            'pending_setup' => $administrators->merge($hr)->reject(fn (User $user): bool => $user->hasCompletedSetup())->count(),
        ];
    }

    /**
     * The audit trail, as a reviewer asks about it.
     *
     * @return list<Control>
     */
    public function auditing(): array
    {
        return [
            ['label' => 'Audit log', 'value' => 'Every change to HR records, settings, accounts and access is written to an append-only log: who, what, when, from which address. Entries cannot be changed or deleted through the app. Fields that look like passwords, tokens or secrets are replaced with [redacted] before they are written.'],
            ['label' => 'Who reads it', 'value' => 'Administrators and HR for the whole group, on this page. Changed values are shown only to those who see everyone\'s pay, since a change can carry pay figures.'],
        ];
    }

    /**
     * @return list<Limit>
     */
    private function limits(string $name, Request $request): array
    {
        $limiter = RateLimiter::limiter($name);

        if ($limiter === null) {
            return [];
        }

        try {
            $limits = $limiter($request);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(is_array($limits) ? $limits : [$limits], fn (mixed $limit): bool => $limit instanceof Limit));
    }

    /** A limit in words. A limit counted by the visitor's address alone is said to be per address, any other per account. */
    private function describeLimit(Limit $limit, string $what, Request $request): string
    {
        $seconds = (int) $limit->decaySeconds;
        $per = $seconds === 60 ? 'a minute' : ($seconds % 60 === 0 ? ($seconds / 60).' minutes' : $seconds.' seconds');

        return 'At most '.$limit->maxAttempts.' '.$what.' '.$per.((string) $limit->key === (string) $request->ip() ? ' from one address' : ' for one account').'.';
    }

    private function minutes(int $minutes): string
    {
        if ($minutes > 0 && $minutes % 60 === 0) {
            return ($minutes / 60).' '.Str::plural('hour', $minutes / 60);
        }

        return $minutes.' '.Str::plural('minute', $minutes);
    }
}
