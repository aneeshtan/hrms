<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Branding\Branding;
use App\Mail\StaffActionMail;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->role(Role::Administrator)->create();
    }

    /** @return array<string, mixed> */
    private function form(array $overrides = []): array
    {
        return array_replace_recursive([
            'product_name' => 'Northwind People',
            'short_name' => 'Northwind',
            'product_word' => '',
            'organisation_name' => 'Northwind Trading',
            'organisation_address' => "12 Harbour Road\nPort Town",
            'letterhead_address' => '12 Harbour Road, Port Town',
            'website' => 'northwind.example',
            'support_email' => 'hr@northwind.example',
            'mail_from_name' => 'Northwind People',
            'tagline' => 'Welcome back.',
            'tagline_detail' => 'Your HR in one place.',
            'colours' => ['primary' => '#0F766E', 'secondary' => '#2563eb', 'accent' => '#f59e0b', 'sidebar' => '#1f2937'],
            'font_family' => 'Inter',
            'timezone' => 'Europe/London',
        ], $overrides);
    }

    public function test_the_default_brand_is_neutral(): void
    {
        $brand = app(Branding::class);

        $this->assertSame('HRMS', $brand->productName());
        $this->assertSame('Example Company', $brand->organisationName());
        $this->assertSame(StaffActionMail::ADDRESS, $brand->mailFromAddress());
        $this->assertSame('HRMS', $brand->mailFromName());
        $this->assertSame('', $brand->organisationAddress());
        $this->assertStringContainsString('--violet:#4f46e5', $brand->cssVariables());
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $brand->appIconUrl());
        $this->assertNull($brand->faviconUrl());
    }

    public function test_an_administrator_saves_the_brand_and_every_page_shows_it(): void
    {
        $this->actingAsStaff($this->admin)->get(route('hr.branding.edit'))->assertOk()
            ->assertSee('Save branding')->assertSee('type="color"', false);

        $this->actingAsStaff($this->admin)->post(route('hr.branding.update'), $this->form())
            ->assertRedirect(route('hr.branding.edit'))->assertSessionHasNoErrors();

        $saved = Setting::query()->where('key', Branding::SETTING)->sole();
        $this->assertSame('Northwind People', json_decode($saved->value, true)['product_name']);
        $this->assertTrue(AuditLog::query()->where('action', 'setting_changed')->where('entity_id', Branding::SETTING)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'brand_saved')->exists());

        $this->actingAsStaff($this->admin)->get(route('hr.index'))->assertOk()
            ->assertSee('<title>HR Centre · Northwind People</title>', false)
            ->assertSee('--violet:#0f766e', false)
            ->assertSee('--deep-indigo:#1f2937', false)
            ->assertSee('family=Inter', false);

        $this->app['auth']->forgetGuards();
        $this->get(route('login'))->assertOk()->assertSee('Sign in · Northwind People', false)->assertSee('Welcome back.');
        $this->assertSame('Northwind Trading', app(Branding::class)->organisationName());
        $this->assertSame('12 Harbour Road, Port Town', app(Branding::class)->organisationAddress());
    }

    public function test_only_administrators_open_or_save_the_branding_page(): void
    {
        foreach ([Role::HumanResources, Role::Employee] as $role) {
            $user = User::factory()->role($role)->create();
            $this->actingAsStaff($user)->get(route('hr.branding.edit'))->assertForbidden();
            $this->actingAsStaff($user)->post(route('hr.branding.update'), $this->form())->assertForbidden();
        }

        $this->assertFalse(Setting::query()->where('key', Branding::SETTING)->exists());
    }

    public function test_colours_and_pictures_are_checked(): void
    {
        $this->actingAsStaff($this->admin)->post(route('hr.branding.update'), $this->form(['colours' => ['primary' => 'red;}body{']]))
            ->assertSessionHasErrors('colours.primary');

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->actingAsStaff($this->admin)->post(route('hr.branding.update'), $this->form(['logo_lockup' => $svg]))
            ->assertSessionHasErrors('logo_lockup');

        $this->assertFalse(Setting::query()->where('key', Branding::SETTING)->exists());
    }

    public function test_an_uploaded_logo_is_redrawn_and_served_without_a_file_extension(): void
    {
        Storage::fake(Branding::DISK);

        $this->actingAsStaff($this->admin)->post(route('hr.branding.update'), $this->form([
            'logo_lockup' => UploadedFile::fake()->image('logo.png', 400, 80),
            'logo_lockup_on_light' => UploadedFile::fake()->image('logo-light.jpg', 400, 80),
        ]))->assertSessionHasNoErrors();

        $brand = app(Branding::class);
        $url = $brand->logoLockupUrl();
        $this->assertStringStartsWith(route('brand.image', ['image' => 'logo-lockup']), $url);
        $this->assertStringNotContainsString('.png', $url);
        $this->assertNotNull($brand->letterheadFile('logo'));
        $this->assertNull($brand->letterheadFile('watermark'));

        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('brand.image', ['image' => 'favicon']))->assertNotFound();
    }

    public function test_staff_notices_carry_the_brand_and_only_its_sender_is_let_through(): void
    {
        config(['hr.brand.mail_from_address' => 'noreply@northwind.example']);
        $this->actingAsStaff($this->admin)->post(route('hr.branding.update'), $this->form())->assertSessionHasNoErrors();

        $this->assertSame('noreply@northwind.example', StaffActionMail::fromAddress());
        $this->assertSame('Northwind People', StaffActionMail::fromName());

        $notice = (new Email)->from(new Address('noreply@northwind.example', 'Northwind People'));
        $notice->getHeaders()->addTextHeader(StaffActionMail::header(), '1');
        $this->assertSame('X-Staff-Notice', StaffActionMail::header());
        $this->assertTrue(StaffActionMail::allows($notice));

        $other = (new Email)->from(new Address(StaffActionMail::ADDRESS, 'Someone'));
        $other->getHeaders()->addTextHeader(StaffActionMail::header(), '1');
        $this->assertFalse(StaffActionMail::allows($other));
    }
}
