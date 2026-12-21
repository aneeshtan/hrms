<?php

namespace Tests\Feature\Audit;

use App\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use LogicException;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_redacts_secret_fields_and_keeps_business_fields(): void
    {
        $entry = $this->app->make(AuditLogger::class)->record('mailbox_updated', after: [
            'imap_pass' => 'zoho-app-password',
            'client_secret' => 'oauth-secret',
            'api_key' => 'provider-key',
            'hs_code' => '8471.30',
            'country_code' => 'AE',
            'provider' => ['refresh_token' => 'refresh', 'tenant' => 'example'],
        ]);

        $this->assertSame([
            'imap_pass' => '[redacted]',
            'client_secret' => '[redacted]',
            'api_key' => '[redacted]',
            'hs_code' => '8471.30',
            'country_code' => 'AE',
            'provider' => ['refresh_token' => '[redacted]', 'tenant' => 'example'],
        ], $entry->fresh()->after);
    }

    public function test_records_the_actor_ip_address_and_browser(): void
    {
        $user = User::factory()->create();
        $this->app->instance('request', Request::create('/portal', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'Test Browser']));

        $this->app->make(AuditLogger::class)->record('portal_viewed', $user, 'user', $user->id);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'portal_viewed',
            'user_id' => $user->id,
            'ip_address' => '203.0.113.7',
            'user_agent' => 'Test Browser',
        ]);
    }

    public function test_entries_cannot_be_changed(): void
    {
        $entry = $this->app->make(AuditLogger::class)->record('login_failed');

        $this->expectExceptionObject(new LogicException('Audit log entries cannot be changed.'));

        $entry->update(['action' => 'login_succeeded']);
    }

    public function test_entries_cannot_be_deleted(): void
    {
        $entry = $this->app->make(AuditLogger::class)->record('login_failed');

        $this->expectExceptionObject(new LogicException('Audit log entries cannot be deleted.'));

        $entry->delete();
    }
}
