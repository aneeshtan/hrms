<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Auth\StaffSignIn;
use App\Hr\LetterType;
use App\Models\HrLetter;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class HrEditionTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Words of the default brand that must never show once the install runs under another brand. */
    private const FORBIDDEN = ['HRMS', 'Example Company'];

    /** @return array<string, mixed> */
    public static function acmeBrand(): array
    {
        return [
            'product_name' => 'Acme People',
            'short_name' => 'Acme',
            'product_word' => '',
            'description' => 'Acme People',
            'organisation_name' => 'Acme Holdings',
            'organisation_address' => ['1 Example Street', 'Example City'],
            'letterhead_address' => '1 Example Street, Example City',
            'website' => 'acme.example',
            'website_url' => 'https://acme.example',
            'support_email' => 'help@acme.example',
            'mail_from_address' => 'noreply@acme.example',
            'mail_from_name' => 'Acme People',
            'email_placeholder' => 'name@acme.example',
            'tagline' => 'People first.',
            'tagline_detail' => 'Leave, attendance and pay in one place.',
            'logo_lockup' => 'assets/images/acme-lockup-white.png',
            'logo_lockup_on_light' => 'assets/images/acme-lockup.png',
            'logo_mark' => 'assets/images/acme-mark.png',
            'favicon' => 'assets/images/acme-favicon.png',
            'app_icon' => 'assets/images/acme-icon.png',
            'letterhead' => ['logo' => null, 'mark' => null, 'bar' => null, 'watermark' => null],
            'colours' => ['primary' => '#0f766e', 'primary_dark' => '#115e59', 'secondary' => '#2563eb', 'accent' => '#f59e0b', 'sidebar' => '#1f2937', 'sidebar_active' => '#374151', 'on_primary' => '#ffffff', 'theme' => '#1f2937'],
            'font_family' => 'Inter',
            'timezone' => 'Europe/London',
        ];
    }

    private function hrEdition(): void
    {
        config(['hr.brand' => self::acmeBrand(), 'hr.auth.two_factor_issuer' => 'Acme People']);
    }

    private function assertNoDefaultBrandWords(string $html, string $where): void
    {
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsString($word, $html, "{$where} shows \"{$word}\".");
        }
    }

    public function test_addresses_outside_the_people_area_are_not_found(): void
    {
        $this->hrEdition();
        $admin = User::factory()->role(Role::Administrator)->create();

        foreach (['/team', '/directory/companies', '/settings', '/tv/ABCDE', '/SOMECUSTOMER'] as $path) {
            $this->actingAsStaff($admin)->get($path)->assertNotFound();
        }
        $this->actingAsStaff($admin)->post('/portal/api')->assertNotFound();
    }

    public function test_home_addresses_open_the_hr_centre(): void
    {
        $this->hrEdition();
        $person = User::factory()->role(Role::Employee)->create();

        $this->get('/')->assertRedirect(route('hr.index'));
        $this->get(route('hr.index'))->assertRedirect(route('login'));
        $this->actingAsStaff($person)->get('/')->assertRedirect(route('hr.index'));
        $this->actingAsStaff($person)->get(route('portal.home'))->assertRedirect(route('hr.index'));
    }

    public function test_hr_centre_renders_in_the_hr_shell_under_the_brand(): void
    {
        $this->hrEdition();
        $person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);

        $html = $this->actingAsStaff($person)->get(route('hr.index'))->assertOk()
            ->assertSee('<body class="hr-shell">', false)
            ->assertSee('Acme People')
            ->assertSee('--violet:#0f766e', false)
            ->assertSee('family=Inter', false)
            ->assertSee(route('brand.manifest'), false)
            ->assertSee('assets/css/hr-people.css', false)
            ->assertSee('Sign out')
            ->assertDontSee('hr-portal.js', false)
            ->assertDontSee('mailbox-sync', false)
            ->getContent();

        $this->assertNoDefaultBrandWords((string) $html, 'HR Centre');
    }

    public function test_the_sign_in_page_shows_only_the_brand(): void
    {
        $this->hrEdition();

        $html = (string) $this->get(route('login'))->assertOk()
            ->assertSee('Sign in · Acme People', false)
            ->assertSee('People first.')
            ->assertSee('name@acme.example', false)
            ->getContent();

        $this->assertNoDefaultBrandWords($html, 'The sign-in page');
    }

    public function test_an_hr_letter_prints_under_the_brand(): void
    {
        $this->hrEdition();
        $person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $letter = HrLetter::factory()->create([
            'user_id' => $person->id, 'type' => LetterType::Employment, 'status' => HrLetter::ISSUED,
            'issued_at' => now(), 'reference' => 'HR-2027-0001', 'code' => 'ABCDEFGH2345', 'body' => 'Sami Staff works here.',
        ]);

        $html = view('hr.letter', ['letter' => $letter, 'paragraphs' => ['Sami Staff works here.'], 'checkAddress' => null])->render();

        $this->assertStringContainsString('For Acme Holdings,', $html);
        $this->assertStringContainsString('1 Example Street, Example City', $html);
        $this->assertStringNotContainsString('class="lh-logo"', $html);
        $this->assertNoDefaultBrandWords($html, 'The letter');
    }

    public function test_sign_in_lands_on_the_hr_centre(): void
    {
        $this->hrEdition();
        $person = User::factory()->role(Role::Employee)->create();

        $request = Request::create('/login', 'POST');
        $session = app('session')->driver();
        $session->start();
        $request->setLaravelSession($session);

        $this->assertSame(route('hr.index'), app(StaffSignIn::class)->establish($request, $person, 'password')->getTargetUrl());
    }

    public function test_the_manifest_is_served_without_a_file_extension(): void
    {
        $this->hrEdition();

        $this->get(route('brand.manifest'))->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('name', 'Acme People')
            ->assertJsonPath('short_name', 'Acme')
            ->assertJsonPath('theme_color', '#1f2937');
        $this->assertStringNotContainsString('.', basename(parse_url(route('brand.manifest'), PHP_URL_PATH)));
    }
}
