<?php

namespace Tests\Feature\Settings;

use App\Auth\Role;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class SettingsStoreTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_secret_is_encrypted_at_rest_and_hidden_from_serialization(): void
    {
        $settings = $this->app->make(SettingsStore::class);

        $settings->setSecret('payroll_api_key', 'payroll-live-key-123');

        $storedValue = DB::table('settings')->where('key', 'payroll_api_key')->value('value');
        $this->assertStringStartsWith('vault:', $storedValue);
        $this->assertStringNotContainsString('payroll-live-key-123', $storedValue);
        $this->assertTrue($settings->hasSecret('payroll_api_key'));
        $this->assertSame('payroll-live-key-123', $settings->getSecret('payroll_api_key'));
        $this->assertArrayNotHasKey('value', Setting::query()->sole()->toArray());
    }

    public function test_secret_cannot_be_read_through_the_general_getter(): void
    {
        $settings = $this->app->make(SettingsStore::class);
        $settings->setSecret('payroll_api_key', 'payroll-live-key-123');

        $this->expectExceptionObject(new LogicException('Setting [payroll_api_key] is secret; use getSecret() in server-side code only.'));

        $settings->get('payroll_api_key');
    }

    public function test_secret_change_is_audited_without_its_value(): void
    {
        $settings = $this->app->make(SettingsStore::class);
        $administrator = User::factory()->role(Role::Administrator)->create();

        $settings->setSecret('payroll_api_key', 'payroll-live-key-123', $administrator);

        $entry = AuditLog::query()->where('action', 'setting_secret_changed')->sole();
        $this->assertSame($administrator->id, $entry->user_id);
        $this->assertSame(['is_set' => true], $entry->context);
        $this->assertStringNotContainsString('payroll-live-key-123', json_encode($entry->getAttributes()));
    }

    public function test_clearing_a_secret_leaves_it_unset(): void
    {
        $settings = $this->app->make(SettingsStore::class);
        $settings->setSecret('payroll_api_key', 'payroll-live-key-123');

        $settings->setSecret('payroll_api_key', null);

        $this->assertFalse($settings->hasSecret('payroll_api_key'));
        $this->assertNull($settings->getSecret('payroll_api_key'));
    }

    public function test_plain_setting_round_trips_and_audits_the_previous_value(): void
    {
        $settings = $this->app->make(SettingsStore::class);
        $settings->set('quote_pricing_defaults', ['air' => 'procurement-air']);

        $settings->set('quote_pricing_defaults', ['air' => 'procurement-desk']);

        $this->assertSame(['air' => 'procurement-desk'], $settings->get('quote_pricing_defaults'));
        $entry = AuditLog::query()->where('action', 'setting_changed')->latest('id')->first();
        $this->assertSame(['value' => ['air' => 'procurement-air']], $entry->before);
        $this->assertSame(['value' => ['air' => 'procurement-desk']], $entry->after);
    }

    public function test_missing_setting_returns_the_default(): void
    {
        $value = $this->app->make(SettingsStore::class)->get('not_configured', 'fallback');

        $this->assertSame('fallback', $value);
    }
}
