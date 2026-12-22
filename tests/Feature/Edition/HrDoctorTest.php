<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Models\AuditLog;
use App\Models\HrAccessGrant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class HrDoctorTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::query()->count();
        config([
            'app.debug' => false,
            'app.url' => 'https://people.acme.example',
            'session.secure' => true,
            'session.http_only' => true,
            'session.encrypt' => true,
            'mail.default' => 'smtp',
            'hr.brand.mail_from_address' => 'noreply@acme.example',
            'hr.backup_key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'hr.demo.hrms.enabled' => false,
        ]);
        User::factory()->count(2)->role(Role::Administrator)->create();
        $this->app['env'] = 'production';
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    public function test_a_healthy_install_passes_and_reports_as_json(): void
    {
        $audits = AuditLog::query()->count();
        $settings = Setting::query()->count();

        $exit = Artisan::call('hr:doctor', ['--json' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $report = json_decode($output, true);

        $this->assertTrue($report['ok']);
        $checks = collect($report['checks'])->keyBy('key');
        foreach (['app_key', 'data_vault', 'database', 'migrations', 'mail', 'storage', 'queue', 'scheduler', 'backup_key', 'backup', 'app_env', 'debug', 'https', 'cookies', 'two_factor', 'demo', 'administrators', 'grants'] as $key) {
            $this->assertTrue($checks->has($key), $key.' is checked');
        }
        $this->assertSame('ok', $checks['administrators']['status']);
        $this->assertSame('ok', $checks['two_factor']['status']);
        $this->assertSame('ok', $checks['mail']['status']);

        $this->assertSame($audits, AuditLog::query()->count(), 'The doctor writes nothing.');
        $this->assertSame($settings, Setting::query()->count());
    }

    public function test_an_environment_other_than_production_fails(): void
    {
        $this->app['env'] = 'local';

        $this->assertSame(1, Artisan::call('hr:doctor', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);
        $check = collect($report['checks'])->keyBy('key')['app_env'];

        $this->assertFalse($report['ok']);
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('APP_ENV is "local", not production', $check['detail']);
        $this->assertStringContainsString('Set APP_ENV=production', $check['detail']);
    }

    public function test_the_demo_fails_when_it_is_on_without_an_access_code(): void
    {
        config(['hr.demo.hrms.enabled' => true, 'hr.demo.hrms.access_code' => '']);

        $this->assertSame(1, Artisan::call('hr:doctor', ['--json' => true]));
        $check = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key')['demo'];
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('Set HRMS_DEMO_CODE', $check['detail']);

        config(['hr.demo.hrms.access_code' => 'open-sesame-2027']);
        $this->assertSame(0, Artisan::call('hr:doctor', ['--json' => true]));
        $this->assertSame('ok', collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key')['demo']['status']);
    }

    public function test_debug_mode_plain_http_and_insecure_cookies_fail(): void
    {
        config(['app.debug' => true, 'app.url' => 'http://people.acme.example', 'session.secure' => false]);

        $this->assertSame(1, Artisan::call('hr:doctor', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);
        $checks = collect($report['checks'])->keyBy('key');

        $this->assertFalse($report['ok']);
        $this->assertSame('fail', $checks['debug']['status']);
        $this->assertSame('fail', $checks['https']['status']);
        $this->assertSame('fail', $checks['cookies']['status']);
        $this->assertStringContainsString('Secure', $checks['cookies']['detail']);

        $this->assertSame(1, Artisan::call('hr:doctor'));
        $this->assertStringContainsString('3 failed', Artisan::output());
    }

    public function test_no_administrator_and_the_default_sender_are_reported(): void
    {
        User::query()->update(['is_active' => false]);

        $this->assertSame(1, Artisan::call('hr:doctor', ['--json' => true]));
        $checks = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key');
        $this->assertSame('fail', $checks['administrators']['status']);

        config(['hr.brand.mail_from_address' => 'noreply@example.com']);
        Artisan::call('hr:doctor', ['--json' => true]);
        $this->assertSame('warn', collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key')['mail']['status']);
    }

    public function test_grants_of_disabled_accounts_and_unfinished_administrators_are_warned_about(): void
    {
        $leaver = User::factory()->role(Role::HumanResources)->create(['is_active' => false]);
        HrAccessGrant::query()->create(['user_id' => $leaver->id, 'level' => HrAccessGrant::GROUP]);
        User::factory()->role(Role::Administrator)->pendingSetup()->create();

        $this->assertSame(0, Artisan::call('hr:doctor', ['--json' => true]), 'Warnings alone do not fail.');
        $checks = collect(json_decode(Artisan::output(), true)['checks'])->keyBy('key');

        $this->assertSame('warn', $checks['grants']['status']);
        $this->assertStringContainsString('1 grant belongs to a disabled account', $checks['grants']['detail']);
        $this->assertSame('warn', $checks['administrators']['status']);
        $this->assertStringContainsString('not finished setting up', $checks['administrators']['detail']);
    }
}
