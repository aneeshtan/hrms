<?php

namespace Tests\Feature\Demo;

use App\Auth\Role;
use App\Demo\HrmsDemo;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The HRMS demo's front door and its separation from the live system. The demo's own database is stood in for by the
 * test database: what is checked here is the gate, the sign-in and the configuration the demo switches to.
 */
class HrmsDemoTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function tearDown(): void
    {
        HrmsDemo::deactivate();

        parent::tearDown();
    }

    /** Serves the following requests as the demo, keeping the test database. */
    private function asDemo(string $code = ''): void
    {
        $database = config('database.default');
        $connection = config('database.connections.'.$database);
        $session = config('session.driver');

        HrmsDemo::activate();
        config([
            'database.default' => $database,
            'database.connections.'.HrmsDemo::CONNECTION => $connection,
            'session.driver' => $session,
            'cache.default' => 'array',
            'cache.limiter' => 'array',
            'hr.demo.hrms.access_code' => $code,
        ]);
        file_exists(HrmsDemo::databasePath()) || file_put_contents(HrmsDemo::databasePath(), 'demo');
    }

    /** What a visitor reads on the page, without its scripts and styles. */
    private function wordsOf(string $html): string
    {
        return strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#si', '', $html));
    }

    private function persona(string $key, Role $role): User
    {
        return User::factory()->role($role)->create(['email' => HrmsDemo::PERSONAS[$key]['email'], 'name' => 'Sample '.ucfirst($key)]);
    }

    public function test_outside_the_demo_its_pages_are_not_found_and_sign_in_asks_for_a_password(): void
    {
        $this->get('/enter')->assertNotFound();
        $this->post('/enter', ['persona' => 'chief'])->assertNotFound();
        $this->get(route('login'))->assertOk()->assertSee('Password');
        $this->assertFalse(HrmsDemo::active());
    }

    public function test_the_demo_runs_on_its_own_database_brand_session_and_files(): void
    {
        $live = config('database.default');
        config(['hr.demo.hrms.url' => 'https://demo.example.com/demo/HRMS']);
        HrmsDemo::activate();

        $this->assertSame(HrmsDemo::CONNECTION, config('database.default'));
        $this->assertNotSame($live, config('database.default'));
        $this->assertStringEndsWith('hrms-demo/demo.sqlite', (string) config('database.connections.hrms_demo.database'));
        $this->assertSame('hrms_demo_session', config('session.cookie'));
        $this->assertSame('file', config('session.driver'));
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('sync', config('queue.default'));
        $this->assertSame(HrmsDemo::CONNECTION, config('cache.default'));
        $this->assertStringContainsString('hrms-demo', (string) config('filesystems.disks.documents.root'));
        $this->assertNull(config('services.public_site.url'));
        $this->assertSame('Meridian People', config('hr.brand.product_name'));
        $this->assertStringNotContainsString('Example Company', json_encode(config('hr.brand')));
        $this->assertSame('https://demo.example.com/demo/HRMS', config('app.url'));
        $this->assertSame('https://demo.example.com', config('app.asset_url'));
    }

    public function test_a_visitor_chooses_who_to_sign_in_as_and_lands_in_the_people_area(): void
    {
        $this->asDemo();
        $chief = $this->persona('chief', Role::HumanResources);
        $this->persona('employee', Role::Employee);

        $this->get(route('hr.index'))->assertRedirect(route('demo.hrms.enter'));
        $this->get(route('login'))->assertRedirect(route('demo.hrms.enter'));
        $this->get('/')->assertRedirect(route('hr.index'));

        $page = $this->get(route('demo.hrms.enter'))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Choose who to sign in as')->assertSee('Group HR director')->assertSee('Country manager, UK')
            ->assertDontSee('Access code');
        $this->assertStringNotContainsString('Example Company', $this->wordsOf($page->getContent()));

        $this->post(route('demo.hrms.sign-in'), ['persona' => 'chief'])->assertRedirect(route('hr.index'));
        $this->assertAuthenticatedAs($chief);

        $home = $this->get(route('hr.index'))->assertOk()->assertSee('Demonstration.')->assertSee('Switch person')->assertSee('Meridian');
        $this->assertStringNotContainsString('Example Company', $this->wordsOf($home->getContent()));

        // Switching person from inside the demo.
        $this->post(route('demo.hrms.sign-in'), ['persona' => 'employee'])->assertRedirect(route('hr.index'));
        $this->assertSame(HrmsDemo::PERSONAS['employee']['email'], auth()->user()->email);

        // Only the People area is there.
        $this->get('/portal')->assertRedirect(route('hr.index'));
        $this->get('/team')->assertNotFound();
    }

    public function test_an_unknown_or_missing_person_signs_nobody_in(): void
    {
        $this->asDemo();

        $this->post(route('demo.hrms.sign-in'), ['persona' => 'owner'])->assertSessionHasErrors('persona');
        $this->from(route('demo.hrms.enter'))->post(route('demo.hrms.sign-in'), ['persona' => 'admin'])->assertSessionHasErrors('persona');
        $this->assertGuest();
    }

    public function test_with_an_access_code_set_nobody_gets_in_without_it(): void
    {
        $this->asDemo('open-sesame');
        $this->persona('manager', Role::Manager);

        $this->get(route('demo.hrms.enter'))->assertOk()->assertSee('Access code');
        $this->post('/login', ['email' => HrmsDemo::PERSONAS['manager']['email'], 'password' => 'password'])->assertRedirect(route('demo.hrms.enter'));
        $this->assertGuest();
        $this->from(route('demo.hrms.enter'))->post(route('demo.hrms.sign-in'), ['persona' => 'manager', 'code' => 'guess'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post(route('demo.hrms.sign-in'), ['persona' => 'manager', 'code' => 'open-sesame'])->assertRedirect(route('hr.index'));
        $this->assertAuthenticated();
        $this->get(route('demo.hrms.enter'))->assertOk()->assertDontSee('Access code');
    }

    public function test_a_demo_that_has_not_been_built_says_so(): void
    {
        $this->asDemo();
        @unlink(HrmsDemo::databasePath());

        $this->get(route('demo.hrms.enter'))->assertStatus(503)->assertSee('being prepared');
    }

    public function test_switched_off_the_demo_address_serves_nothing(): void
    {
        config(['hr.demo.hrms.enabled' => false]);
        $_SERVER[HrmsDemo::SERVER_FLAG] = '1';

        try {
            $this->get('/')->assertNotFound();
            $this->get(route('login'))->assertNotFound();
        } finally {
            unset($_SERVER[HrmsDemo::SERVER_FLAG]);
        }
    }
}
