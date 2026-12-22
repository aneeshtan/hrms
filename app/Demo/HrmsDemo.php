<?php

namespace App\Demo;

use App\Auth\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The HRMS demo: the People area shown to a prospective client as a product of its own, at /demo/HRMS on any address
 * this app answers. A request under that path is served under the demo's own brand, from the demo's
 * own database of sample people (storage/app/hrms-demo/demo.sqlite), with its own session cookie, cache and files.
 * Nothing of the live system is read or written, no email leaves it, and `hr:demo:build` puts it back to new.
 *
 * public/index.php marks the request before Laravel starts; activate() then points the configuration at the demo
 * before any route, session or query.
 */
final class HrmsDemo
{
    public const CONNECTION = 'hrms_demo';

    /** Set on the request by public/index.php when the address is under the demo's path. */
    public const SERVER_FLAG = 'HRMS_DEMO';

    /**
     * Who a visitor can sign in as, in the order shown. The emails are the seeder's (Database\Seeders\HrmsDemoSeeder).
     *
     * @var array<string, array{email: string, title: string, sees: string}>
     */
    public const PERSONAS = [
        'chief' => ['email' => 'chief.hr@meridian.example', 'title' => 'Group HR director', 'sees' => 'Everyone in the group: every country, company and branch, pay included. Head office payroll, with payslips, is worked out here.'],
        'country' => ['email' => 'hr.uae@meridian.example', 'title' => 'Country HR manager, UAE', 'sees' => 'Only the companies and branches in the UAE, with their pay.'],
        'company' => ['email' => 'hr.riyadh@meridian.example', 'title' => 'Company HR officer, Riyadh', 'sees' => 'One company and its branches. Runs HR there but does not see pay.'],
        'viewer' => ['email' => 'gm.uk@meridian.example', 'title' => 'Country manager, UK', 'sees' => 'Reads people, attendance, calendar and reports for the UK. Changes nothing.'],
        'manager' => ['email' => 'manager@meridian.example', 'title' => 'Line manager', 'sees' => 'Their own team: approves leave, sets goals, reviews performance.'],
        'employee' => ['email' => 'employee@meridian.example', 'title' => 'Employee', 'sees' => 'Their own leave, documents, learning and requests.'],
        'admin' => ['email' => 'admin@meridian.example', 'title' => 'System administrator', 'sees' => 'Everything, plus branding, staff accounts and who has HR access.'],
    ];

    private static bool $active = false;

    public static function enabled(): bool
    {
        return (bool) config('hr.demo.hrms.enabled', false);
    }

    /** Whether this request (or command) is being served as the demo. */
    public static function active(): bool
    {
        return self::$active;
    }

    /** Whether public/index.php marked this request as under the demo's path. */
    public static function requested(): bool
    {
        return ($_SERVER[self::SERVER_FLAG] ?? null) === '1';
    }

    public static function databasePath(): string
    {
        return storage_path('app/hrms-demo/demo.sqlite');
    }

    public static function isBuilt(): bool
    {
        return is_file(self::databasePath()) && filesize(self::databasePath()) > 0;
    }

    /**
     * Points the configuration at the demo. Called while the app registers its services, before anything reads the
     * database, the session or the brand.
     *
     * @param  string|null  $database  Another database file to use (the build writes a new one beside the old).
     */
    public static function activate(?string $database = null): void
    {
        self::$active = true;
        $storage = storage_path('app/hrms-demo');
        $url = rtrim((string) config('hr.demo.hrms.url'), '/');

        config([
            'hr.brand' => self::brand(),
            'hr.auth.two_factor_issuer' => 'Meridian People',
            'hr.auth.trusted_device_cookie' => 'hrms_demo_device',

            'database.connections.'.self::CONNECTION => [
                'driver' => 'sqlite',
                'url' => null,
                'database' => $database ?? self::databasePath(),
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => 5000,
                'journal_mode' => 'WAL',
            ],
            'database.default' => self::CONNECTION,

            'session.driver' => 'file',
            'session.files' => $storage.'/sessions',
            'session.cookie' => 'hrms_demo_session',
            'session.path' => '/demo',
            'session.connection' => null,

            'cache.stores.'.self::CONNECTION => ['driver' => 'file', 'path' => $storage.'/cache', 'lock_path' => $storage.'/cache'],
            'cache.default' => self::CONNECTION,
            'cache.limiter' => self::CONNECTION,

            'queue.default' => 'sync',
            'mail.default' => 'array',

            'filesystems.disks.local.root' => $storage.'/files',
            'filesystems.disks.documents.root' => $storage.'/files/documents',

            // The demo is not the public letter-check domain, even when it is opened on it.
            'services.public_site.url' => null,
        ]);

        if ($url !== '') {
            $parts = parse_url($url);
            config([
                'app.url' => $url,
                // Style sheets and scripts are plain files: they are served from the address's root, not under /demo.
                'app.asset_url' => ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? 'localhost').(isset($parts['port']) ? ':'.$parts['port'] : ''),
            ]);
        }

        foreach ([$storage, $storage.'/sessions', $storage.'/cache', $storage.'/files'] as $directory) {
            is_dir($directory) || @mkdir($directory, 0775, true);
        }
    }

    /** Back to the live configuration: only tests and the build command need this. */
    public static function deactivate(): void
    {
        self::$active = false;
    }

    /** The person behind a persona, when the demo database holds them. */
    public static function persona(string $key): ?User
    {
        $persona = self::PERSONAS[$key] ?? null;

        return $persona === null ? null : User::query()->where('email', $persona['email'])->where('is_active', true)->first();
    }

    /** The persona a signed-in demo user is, for the bar across the top. */
    public static function personaOf(?User $user): ?array
    {
        foreach (self::PERSONAS as $key => $persona) {
            if ($user !== null && $user->email === $persona['email']) {
                return ['key' => $key, ...$persona];
            }
        }

        return $user === null ? null : ['key' => null, 'email' => $user->email, 'title' => $user->role instanceof Role ? $user->role->label() : 'Staff', 'sees' => ''];
    }

    /**
     * The demo's brand: a made-up group, so the page shows how the product looks under a client's own name.
     *
     * @return array<string, mixed>
     */
    public static function brand(): array
    {
        return [
            'product_name' => 'Meridian People',
            'short_name' => 'Meridian',
            'product_word' => 'People',
            'description' => 'Meridian People: HR for a group of companies, in one place.',
            'organisation_name' => 'Meridian Group',
            'organisation_address' => ['Level 14, One Central', 'Dubai, United Arab Emirates'],
            'letterhead_address' => 'Level 14, One Central, Dubai, UAE',
            'website' => 'meridian.example',
            'website_url' => 'https://meridian.example',
            'support_email' => 'people@meridian.example',
            'mail_from_address' => 'noreply@meridian.example',
            'mail_from_name' => 'Meridian People',
            'email_placeholder' => 'name@meridian.example',
            'tagline' => 'Every company, one HR.',
            'tagline_detail' => 'People, leave, attendance, pay and performance across every country you work in.',
            'logo_lockup' => 'assets/images/demo/meridian-lockup-white.svg',
            'logo_lockup_on_light' => 'assets/images/demo/meridian-lockup.svg',
            'logo_mark' => 'assets/images/demo/meridian-mark-white.svg',
            'favicon' => 'assets/images/demo/meridian-icon.svg',
            'app_icon' => 'assets/images/demo/meridian-icon.svg',
            'letterhead' => ['logo' => null, 'mark' => null, 'bar' => null, 'watermark' => null],
            'colours' => ['primary' => '#08805e', 'primary_dark' => '#066a4d', 'secondary' => '#066a4d', 'accent' => '#08805e', 'sidebar' => '#f6f7f5', 'sidebar_active' => '#e1f2ea', 'on_primary' => '#ffffff', 'theme' => '#f6f7f5'],
            'font_family' => 'Asap',
            'timezone' => 'Asia/Dubai',
        ];
    }

    /** Drops the open connection so the next query opens the demo database named in the configuration now. */
    public static function reconnect(): void
    {
        DB::purge(self::CONNECTION);
    }
}
