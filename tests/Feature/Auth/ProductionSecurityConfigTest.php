<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/**
 * Settings that must hold in production whatever the environment file says.
 */
class ProductionSecurityConfigTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->setEnv($name, $value);
        }

        parent::tearDown();
    }

    public function test_no_environment_setting_switches_off_two_factor_or_enables_sign_in_links(): void
    {
        $this->withEnv(['APP_ENV' => 'local', 'HR_TWO_FACTOR_ENABLED' => 'false', 'HR_LOGIN_LINKS_ENABLED' => 'true']);

        $auth = (require config_path('hr.php'))['auth'];

        $this->assertArrayNotHasKey('two_factor_enabled', $auth);
        $this->assertArrayNotHasKey('login_links_enabled', $auth);
    }

    public function test_production_session_cookies_are_secure_and_encrypted_by_default(): void
    {
        $this->withEnv(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => false, 'SESSION_ENCRYPT' => false]);

        $session = require config_path('session.php');

        $this->assertTrue($session['secure']);
        $this->assertTrue($session['encrypt']);
    }

    public function test_production_ignores_insecure_cookie_debug_and_proxy_overrides(): void
    {
        $this->withEnv([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'true',
            'SESSION_SECURE_COOKIE' => 'false',
            'SESSION_ENCRYPT' => 'false',
            'SESSION_HTTP_ONLY' => 'false',
            'SESSION_SAME_SITE' => 'none',
            'HR_TRUSTED_PROXIES' => '*,192.0.2.10,10.0.0.0/8,not-a-proxy',
        ]);

        $session = require config_path('session.php');
        $app = require config_path('app.php');
        $proxies = (require config_path('hr.php'))['trusted_proxies'];

        $this->assertFalse($app['debug']);
        $this->assertTrue($session['secure']);
        $this->assertTrue($session['encrypt']);
        $this->assertTrue($session['http_only']);
        $this->assertSame('lax', $session['same_site']);
        $this->assertSame(['192.0.2.10', '10.0.0.0/8'], $proxies);
    }

    public function test_an_install_without_app_env_is_production_for_cookies_and_debug_too(): void
    {
        $this->withEnv(['APP_ENV' => false, 'APP_DEBUG' => 'true', 'SESSION_SECURE_COOKIE' => 'false', 'SESSION_ENCRYPT' => 'false', 'SESSION_HTTP_ONLY' => 'false']);

        $session = require config_path('session.php');
        $app = require config_path('app.php');

        $this->assertSame('production', $app['env']);
        $this->assertFalse($app['debug']);
        $this->assertTrue($session['secure']);
        $this->assertTrue($session['encrypt']);
        $this->assertTrue($session['http_only']);
    }

    public function test_the_demo_is_off_unless_switched_on(): void
    {
        $this->withEnv(['HRMS_DEMO_ENABLED' => false]);

        $this->assertFalse((require config_path('hr.php'))['demo']['hrms']['enabled']);
    }

    public function test_office_network_list_rejects_a_wildcard_and_keeps_literal_addresses(): void
    {
        $this->withEnv([
            'APP_ENV' => 'production',
            'HR_OFFICE_IPS' => '*,203.0.113.10,10.0.0.0/8,0.0.0.0/0,not-an-office,2001:db8::/32',
        ]);

        $office = (require config_path('hr.php'))['auth']['office_ips'];

        $this->assertSame(['203.0.113.10', '10.0.0.0/8', '2001:db8::/32'], $office);
    }

    public function test_old_thirty_minute_idle_setting_does_not_shorten_the_session(): void
    {
        $this->withEnv([
            'APP_ENV' => 'production',
            'SESSION_LIFETIME' => '30',
            'HR_IDLE_SESSION_MINUTES' => false,
        ]);

        $session = require config_path('session.php');

        $this->assertSame(480, $session['lifetime']);
    }

    /**
     * @param  array<string, string|false>  $values  False unsets the variable.
     */
    private function withEnv(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->saved[$name] ??= getenv($name);
            $this->setEnv($name, $value);
        }
    }

    private function setEnv(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}
