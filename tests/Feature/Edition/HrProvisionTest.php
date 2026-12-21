<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Branding\Branding;
use App\Models\AuditLog;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class HrProvisionTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        // Migrate now: a lazy refresh inside the command would clear the command's captured output.
        User::query()->count();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_a_fresh_install_gets_its_administrator_brand_company_and_grades(): void
    {
        $exit = Artisan::call('hr:provision', $this->answers());
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $admin = User::query()->where('email', 'ada@acme.example')->sole();
        $this->assertSame(Role::Administrator, $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNull($admin->getRawOriginal('password'));
        $this->assertFalse($admin->hasCompletedSetup());

        $company = HrCompany::query()->sole();
        $this->assertSame('Acme Trading LLC', $company->name);
        $this->assertSame('AE', $company->country);
        $this->assertSame('AED', $company->currency);
        $this->assertSame('Asia/Dubai', $company->timezone);
        $this->assertSame('sun_thu', $company->work_pattern);
        $this->assertSame(HrCompany::DRAFT, $company->status);
        $this->assertSame(11, HrGrade::query()->count());

        $brand = app(Branding::class);
        $this->assertSame('Acme People', $brand->productName());
        $this->assertSame('Acme Group', $brand->organisationName());
        $this->assertSame('#123456', $brand->colours()['primary']);
        $this->assertSame('', $brand->website(), 'Nothing of the default brand is carried over.');
        $this->assertSame([], $brand->organisationAddressLines());

        $this->assertSame(1, UserSetupToken::query()->whereBelongsTo($admin)->count());
        $this->assertStringContainsString('/setup/', $output);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_install_provisioned')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'user_created')->where('entity_id', (string) $admin->id)->exists());

        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_a_second_run_with_the_same_answers_changes_nothing(): void
    {
        Artisan::call('hr:provision', $this->answers());
        $audits = AuditLog::query()->count();
        $settings = Setting::query()->count();

        $exit = Artisan::call('hr:provision', $this->answers());
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Everything was already in place', $output);
        $this->assertStringNotContainsString('/setup/', $output);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, HrCompany::query()->count());
        $this->assertSame(11, HrGrade::query()->count());
        $this->assertSame(1, UserSetupToken::query()->count());
        $this->assertSame($audits, AuditLog::query()->count());
        $this->assertSame($settings, Setting::query()->count());
    }

    public function test_a_database_with_people_on_staff_is_refused_unless_forced(): void
    {
        User::factory()->role(Role::Employee)->create(['email' => 'someone@acme.example']);

        $exit = Artisan::call('hr:provision', $this->answers());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not a new install', Artisan::output());
        $this->assertFalse(User::query()->where('email', 'ada@acme.example')->exists());
        $this->assertSame(0, HrCompany::query()->count());
        $this->assertNull(Setting::query()->where('key', Branding::SETTING)->first());

        $this->assertSame(0, Artisan::call('hr:provision', $this->answers() + ['--force-existing' => true]));
        $this->assertTrue(User::query()->where('email', 'ada@acme.example')->where('role', Role::Administrator->value)->exists());
        $this->assertTrue(User::query()->where('email', 'someone@acme.example')->where('is_active', true)->exists());
        $this->assertSame(1, HrCompany::query()->count());
    }

    public function test_an_email_that_belongs_to_someone_who_is_not_an_administrator_is_refused(): void
    {
        $employee = User::factory()->role(Role::Employee)->create(['email' => 'ada@acme.example']);

        $this->assertSame(1, Artisan::call('hr:provision', $this->answers() + ['--force-existing' => true]));
        $this->assertStringContainsString('not an active administrator', Artisan::output());
        $this->assertSame(Role::Employee, $employee->fresh()->role);
        $this->assertSame(0, HrCompany::query()->count());
    }

    public function test_a_dry_run_shows_the_plan_and_changes_nothing(): void
    {
        $settings = Setting::query()->count();
        $audits = AuditLog::query()->count();

        $exit = Artisan::call('hr:provision', $this->answers() + ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('will create', $output);
        $this->assertStringContainsString('nothing is changed', $output);
        $this->assertStringNotContainsString('/setup/', $output);
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, HrCompany::query()->count());
        $this->assertSame(0, HrGrade::query()->count());
        $this->assertSame($settings, Setting::query()->count());
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_answers_can_come_from_a_file_and_options_win_over_it(): void
    {
        $file = $this->answersFile([
            'brand' => ['name' => 'Acme People', 'organisation' => 'Acme Group', 'website' => 'https://acme.example', 'colours' => ['primary' => '#ABCDEF']],
            'company' => ['name' => 'Acme Trading LLC', 'country' => 'sa', 'currency' => 'sar', 'timezone' => 'Asia/Riyadh', 'working_week' => 'sun_thu'],
            'admin' => ['name' => 'Ada Admin', 'email' => 'Ada@Acme.example'],
        ]);

        $this->assertSame(0, Artisan::call('hr:provision', ['--answers' => $file, '--currency' => 'USD']), Artisan::output());

        $company = HrCompany::query()->sole();
        $this->assertSame('SA', $company->country);
        $this->assertSame('USD', $company->currency);
        $this->assertTrue(User::query()->where('email', 'ada@acme.example')->exists());
        $this->assertSame('acme.example', app(Branding::class)->website());
        $this->assertSame('#abcdef', app(Branding::class)->colours()['primary']);
    }

    public function test_an_answers_file_with_unknown_or_invalid_answers_is_refused(): void
    {
        $unknown = $this->answersFile(['brand' => ['name' => 'Acme People', 'colour' => '#123456']] + $this->fileAnswers());
        $this->assertSame(1, Artisan::call('hr:provision', ['--answers' => $unknown]));
        $this->assertStringContainsString('"brand.colour", which is not an answer this command knows', Artisan::output());

        $invalid = $this->answersFile(array_replace_recursive($this->fileAnswers(), ['company' => ['country' => 'UAE', 'working_week' => 'tue_sat'], 'brand' => ['colours' => ['primary' => 'purple']]]));
        $this->assertSame(1, Artisan::call('hr:provision', ['--answers' => $invalid]));
        $output = Artisan::output();
        $this->assertStringContainsString('two-letter country code', $output);
        $this->assertStringContainsString('mon_fri, mon_sat, sun_thu', $output);
        $this->assertStringContainsString('brand.colours.primary', $output);

        $broken = $this->answersFile([]);
        file_put_contents($broken, '{"brand": ');
        $this->assertSame(1, Artisan::call('hr:provision', ['--answers' => $broken]));
        $this->assertStringContainsString('not a JSON object', Artisan::output());

        $this->assertSame(1, Artisan::call('hr:provision', ['--answers' => '/no/such/answers.json']));
        $this->assertSame(1, Artisan::call('hr:provision', ['--brand-name' => 'Acme People']));
        $this->assertStringContainsString('admin.email', Artisan::output());

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, HrCompany::query()->count());
    }

    public function test_it_will_not_set_up_without_data_vault_keys_or_a_sender(): void
    {
        config(['hr.data_keys' => '', 'hr.brand.mail_from_address' => '']);

        $this->assertSame(1, Artisan::call('hr:provision', $this->answers()));
        $output = Artisan::output();
        $this->assertStringContainsString('HR_DATA_KEYS', $output);
        $this->assertStringContainsString('HR_BRAND_MAIL_FROM_ADDRESS', $output);
        $this->assertSame(0, User::query()->count());
    }

    /** @return array<string, string> */
    private function answers(): array
    {
        return [
            '--brand-name' => 'Acme People',
            '--organisation' => 'Acme Group',
            '--primary-colour' => '#123456',
            '--company' => 'Acme Trading LLC',
            '--country' => 'ae',
            '--currency' => 'aed',
            '--timezone' => 'Asia/Dubai',
            '--working-week' => 'sun_thu',
            '--admin-name' => 'Ada Admin',
            '--admin-email' => 'ada@acme.example',
        ];
    }

    /** @return array<string, mixed> */
    private function fileAnswers(): array
    {
        return [
            'brand' => ['name' => 'Acme People'],
            'company' => ['name' => 'Acme Trading LLC', 'country' => 'AE', 'timezone' => 'Asia/Dubai'],
            'admin' => ['name' => 'Ada Admin', 'email' => 'ada@acme.example'],
        ];
    }

    /** @param  array<string, mixed>  $answers */
    private function answersFile(array $answers): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'hr-answers-');
        file_put_contents($file, json_encode($answers));
        $this->files[] = $file;

        return $file;
    }
}
