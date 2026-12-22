<?php

namespace App\Edition;

use App\Auth\Role;
use App\Demo\HrmsDemo;
use App\Models\HrAccessGrant;
use App\Models\User;
use App\Security\DataVault;
use App\Security\DataVaultException;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The health of an install, read from its running configuration, database and disk, never changed. Each
 * check says ok, warn (works, but an operator should look), fail (must be put right) or info (nothing to judge). The
 * provision command runs the environment checks before it writes anything; the doctor command runs them all.
 *
 * Nothing here contacts another service: mail is judged from its settings, the scheduler and backups from what they
 * leave on this server.
 *
 * @phpstan-type Check array{key: string, label: string, status: string, detail: string}
 */
final class InstallChecks
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public const INFO = 'info';

    /** A database backup older than this many hours is reported. The nightly copy makes a day the normal age. */
    public const BACKUP_MAX_AGE_HOURS = 36;

    /** Waiting jobs above this many are reported as a backlog. */
    public const QUEUE_BACKLOG = 100;

    /** The domain of the default sender in config: a client's install should send from its own. */
    public const DEFAULT_SENDER_DOMAIN = 'example.com';

    /** Folders the app writes to. */
    public const WRITABLE = ['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'];

    /**
     * What must be right before an install is set up: the keys, the database, mail and the disk.
     *
     * @return list<Check>
     */
    public function environment(): array
    {
        $checks = [$this->appKey(), $this->dataVault(), $this->database()];
        $reachable = $checks[2]['status'] === self::OK;

        return [
            ...$checks,
            $reachable ? $this->migrations() : $this->skipped('migrations', 'Database tables'),
            $this->mail(),
            $this->storage(),
            $this->queue($reachable),
            $this->scheduler(),
        ];
    }

    /**
     * Everything an operator checks on a running install.
     *
     * @return list<Check>
     */
    public function all(): array
    {
        $checks = $this->environment();
        $reachable = collect($checks)->firstWhere('key', 'database')['status'] === self::OK;
        $tables = $reachable && collect($checks)->firstWhere('key', 'migrations')['status'] !== self::FAIL;

        return [
            ...$checks,
            $this->backupKey(),
            $this->lastBackup(),
            $this->appEnvironment(),
            $this->debug(),
            $this->httpsUrl(),
            $this->cookies(),
            $this->twoFactor(),
            $this->demo(),
            $tables ? $this->administrators() : $this->skipped('administrators', 'Administrators'),
            $tables ? $this->orphanGrants() : $this->skipped('grants', 'HR access grants'),
        ];
    }

    /** Whether no check failed. @param  list<Check>  $checks */
    public static function passed(array $checks): bool
    {
        return collect($checks)->doesntContain('status', self::FAIL);
    }

    /**
     * The migrations not yet run, by name. Empty when the database cannot be read.
     *
     * @return list<string>
     */
    public function pendingMigrations(): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);

        if (! $migrator->repositoryExists()) {
            return array_keys($files);
        }

        return array_values(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    /** @return Check */
    private function appKey(): array
    {
        return trim((string) config('app.key')) !== ''
            ? $this->check('app_key', 'Application key', self::OK, 'Set.')
            : $this->check('app_key', 'Application key', self::FAIL, 'APP_KEY is empty. Run php artisan key:generate once and keep the key.');
    }

    /** @return Check */
    private function dataVault(): array
    {
        try {
            DataVault::fromConfig((string) config('hr.data_keys'), (string) config('hr.data_key_id'));
        } catch (DataVaultException) {
            return $this->check('data_vault', 'Data vault keys', self::FAIL, 'HR_DATA_KEYS or HR_DATA_KEY_ID is missing or malformed. Run php artisan hr:data-key:generate and keep a copy off the server.');
        }

        return $this->check('data_vault', 'Data vault keys', self::OK, 'Key "'.config('hr.data_key_id').'" encrypts new values.');
    }

    /** @return Check */
    private function backupKey(): array
    {
        return trim((string) config('hr.backup_key')) !== ''
            ? $this->check('backup_key', 'Backup key', self::OK, 'Set: backups leave the server only encrypted.')
            : $this->check('backup_key', 'Backup key', self::WARN, 'HR_BACKUP_KEY is empty: no encrypted copy can be sent off the server. Run php artisan hr:backup-key:generate.');
    }

    /** @return Check */
    private function database(): array
    {
        try {
            DB::connection()->getPdo();
            DB::connection()->select('select 1');
        } catch (Throwable) {
            return $this->check('database', 'Database', self::FAIL, 'The database "'.config('database.default').'" cannot be reached. Check the DB_ settings.');
        }

        return $this->check('database', 'Database', self::OK, 'Reachable ('.DB::connection()->getDriverName().').');
    }

    /** @return Check */
    private function migrations(): array
    {
        $pending = $this->pendingMigrations();

        return $pending === []
            ? $this->check('migrations', 'Database tables', self::OK, 'Every migration has run.')
            : $this->check('migrations', 'Database tables', self::FAIL, count($pending).' '.(count($pending) === 1 ? 'migration has' : 'migrations have').' not run. Run php artisan migrate --force (provision: --migrate).');
    }

    /** @return Check */
    private function mail(): array
    {
        $mailer = (string) config('mail.default');
        $from = trim((string) config('hr.brand.mail_from_address'));

        if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            return $this->check('mail', 'Mail', self::FAIL, 'No sender address. Set HR_BRAND_MAIL_FROM_ADDRESS to the client\'s no-reply address.');
        }

        if (str_ends_with(strtolower($from), '@'.self::DEFAULT_SENDER_DOMAIN)) {
            return $this->check('mail', 'Mail', self::WARN, 'The sender is still the default '.$from.'. Set HR_BRAND_MAIL_FROM_ADDRESS to the client\'s own no-reply address.');
        }

        if (in_array($mailer, ['log', 'array'], true)) {
            return $this->check('mail', 'Mail', self::WARN, 'Mail is kept, not sent (MAIL_MAILER='.$mailer.'). Setup links still print in the console. Sender: '.$from.'.');
        }

        return $this->check('mail', 'Mail', self::OK, 'Sent through "'.$mailer.'" from '.$from.'.');
    }

    /** @return Check */
    private function storage(): array
    {
        $blocked = array_values(array_filter(self::WRITABLE, fn (string $folder): bool => ! is_dir(base_path($folder)) || ! is_writable(base_path($folder))));

        return $blocked === []
            ? $this->check('storage', 'Storage folders', self::OK, 'Writable.')
            : $this->check('storage', 'Storage folders', self::FAIL, 'Not writable by this user: '.implode(', ', $blocked).'.');
    }

    /** @return Check */
    private function queue(bool $reachable): array
    {
        $driver = (string) config('queue.connections.'.config('queue.default').'.driver', config('queue.default'));

        if ($driver === 'sync') {
            return $this->check('queue', 'Queue', self::INFO, 'Jobs run at once (sync). For a large group set QUEUE_CONNECTION=database and run a worker.');
        }

        if ($driver !== 'database' || ! $reachable || ! Schema::hasTable('jobs')) {
            return $this->check('queue', 'Queue', self::INFO, 'Driver "'.$driver.'". Keep a worker running (php artisan queue:work).');
        }

        $waiting = DB::table('jobs')->count();
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $oldest = DB::table('jobs')->min('created_at');
        $stuck = $oldest !== null && (int) $oldest < now()->subHour()->getTimestamp();
        $detail = $waiting.' waiting, '.$failed.' failed.';

        if ($waiting > self::QUEUE_BACKLOG || $stuck) {
            return $this->check('queue', 'Queue', self::WARN, $detail.' Jobs are waiting longer than they should: is the worker running?');
        }

        return $this->check('queue', 'Queue', $failed > 0 ? self::WARN : self::OK, $detail.($failed > 0 ? ' Look at them with php artisan queue:failed.' : ''));
    }

    /** @return Check */
    private function scheduler(): array
    {
        return $this->check('scheduler', 'Scheduler', self::INFO, 'The app keeps no record of the scheduler running. Check that cron runs php artisan schedule:run every minute.');
    }

    /** @return Check */
    private function lastBackup(): array
    {
        $files = glob(storage_path('app/private/backups/database-*.sql.gz')) ?: [];

        if ($files === []) {
            return $this->check('backup', 'Last database backup', self::WARN, 'No backup on this server. hr:backup-database runs nightly when the scheduler runs (MySQL or MariaDB only).');
        }

        $newest = max(array_map('filemtime', $files));
        $hours = (int) floor((time() - $newest) / 3600);
        $when = date('Y-m-d H:i', $newest);

        return $hours > self::BACKUP_MAX_AGE_HOURS
            ? $this->check('backup', 'Last database backup', self::WARN, 'The newest backup on this server is from '.$when.', '.$hours.' hours ago.')
            : $this->check('backup', 'Last database backup', self::OK, 'Taken '.$when.'.');
    }

    /** @return Check */
    private function appEnvironment(): array
    {
        return app()->isProduction()
            ? $this->check('app_env', 'Environment', self::OK, 'production.')
            : $this->check('app_env', 'Environment', self::FAIL, 'APP_ENV is "'.app()->environment().'", not production: generated links follow the request\'s host and the session cookie is not forced Secure. Set APP_ENV=production.');
    }

    /** @return Check */
    private function debug(): array
    {
        return config('app.debug')
            ? $this->check('debug', 'Debug mode', self::FAIL, 'APP_DEBUG is on: error pages show the code and settings. Turn it off.')
            : $this->check('debug', 'Debug mode', self::OK, 'Off.');
    }

    /** @return Check */
    private function httpsUrl(): array
    {
        $url = (string) config('app.url');

        return str_starts_with(strtolower($url), 'https://')
            ? $this->check('https', 'Address', self::OK, $url.' is served over HTTPS.')
            : $this->check('https', 'Address', self::FAIL, 'APP_URL ('.($url === '' ? 'empty' : $url).') is not an https:// address. Setup links would be sent over plain HTTP.');
    }

    /** @return Check */
    private function cookies(): array
    {
        $missing = array_keys(array_filter([
            'Secure' => ! config('session.secure'),
            'HttpOnly' => ! config('session.http_only'),
            'encrypted session' => ! config('session.encrypt'),
        ]));

        return $missing === []
            ? $this->check('cookies', 'Session cookie', self::OK, 'Secure, HttpOnly, SameSite '.config('session.same_site').', session encrypted.')
            : $this->check('cookies', 'Session cookie', self::FAIL, 'Missing: '.implode(', ', $missing).'. Production forces these; check APP_ENV=production.');
    }

    /** @return Check */
    private function twoFactor(): array
    {
        return $this->check('two_factor', 'Two-factor sign-in', self::OK, 'Required for every account: a password and an authenticator code. The app has no switch to turn it off.');
    }

    /** @return Check */
    private function demo(): array
    {
        if (! HrmsDemo::enabled()) {
            return $this->check('demo', 'HRMS demo', self::OK, 'Off.');
        }

        return trim((string) config('hr.demo.hrms.access_code')) === ''
            ? $this->check('demo', 'HRMS demo', self::FAIL, 'The demo is on with no access code: anyone with the address signs in to it as an administrator. Set HRMS_DEMO_CODE, or HRMS_DEMO_ENABLED=false.')
            : $this->check('demo', 'HRMS demo', self::OK, 'On, behind an access code.');
    }

    /** @return Check */
    private function administrators(): array
    {
        $administrators = User::query()->where('role', Role::Administrator->value)->where('is_active', true)->get();
        $unfinished = $administrators->reject(fn (User $user): bool => $user->hasCompletedSetup())->count();
        $tail = $unfinished > 0 ? ' '.$unfinished.' of them '.($unfinished === 1 ? 'has' : 'have').' not finished setting up a password and authenticator.' : '';

        return match (true) {
            $administrators->isEmpty() => $this->check('administrators', 'Administrators', self::FAIL, 'No active administrator. Run php artisan hr:provision or hr:user:create.'),
            $administrators->count() === 1 => $this->check('administrators', 'Administrators', self::WARN, 'One active administrator. A second one avoids being locked out.'.$tail),
            default => $this->check('administrators', 'Administrators', $unfinished > 0 ? self::WARN : self::OK, $administrators->count().' active administrators.'.$tail),
        };
    }

    /** @return Check */
    private function orphanGrants(): array
    {
        $orphans = HrAccessGrant::query()->whereHas('user', fn ($users) => $users->where('is_active', false))->count();

        return $orphans === 0
            ? $this->check('grants', 'HR access grants', self::OK, 'Every grant belongs to an active account.')
            : $this->check('grants', 'HR access grants', self::WARN, $orphans.' '.($orphans === 1 ? 'grant belongs' : 'grants belong').' to a disabled account. Remove '.($orphans === 1 ? 'it' : 'them').' on Roles & permissions.');
    }

    /** @return Check */
    private function skipped(string $key, string $label): array
    {
        return $this->check($key, $label, self::FAIL, 'Not checked: the database or its tables are not ready.');
    }

    /** @return Check */
    private function check(string $key, string $label, string $status, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail];
    }
}
