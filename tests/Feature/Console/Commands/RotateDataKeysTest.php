<?php

namespace Tests\Feature\Console\Commands;

use App\Casts\Vaulted;
use App\Casts\VaultedJson;
use App\Models\EmployeeProfile;
use App\Models\User;
use App\Security\DataVault;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RotateDataKeysTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_re_encrypts_values_written_with_the_previous_key(): void
    {
        $user = User::factory()->create();
        $this->switchToNewDataKey();

        $this->artisan('hr:data-key:rotate')
            ->expectsOutput('users.two_factor_secret: 1 re-encrypted')
            ->expectsOutput('1 value re-encrypted.')
            ->assertSuccessful();

        $this->assertStringStartsWith('vault:test2:', DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
        $this->assertSame(UserFactory::TWO_FACTOR_SECRET, $user->fresh()->two_factor_secret);
    }

    public function test_dry_run_reports_without_changing_anything(): void
    {
        $user = User::factory()->create();
        $this->switchToNewDataKey();

        $this->artisan('hr:data-key:rotate', ['--dry-run' => true])
            ->expectsOutput('users.two_factor_secret: 1 to re-encrypt')
            ->assertSuccessful();

        $this->assertStringStartsWith('vault:test1:', DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
    }

    public function test_reports_nothing_to_do_when_every_value_uses_the_current_key(): void
    {
        User::factory()->create();

        $command = $this->artisan('hr:data-key:rotate');

        $command->expectsOutput('Every vaulted value uses the current key.')->assertSuccessful();
    }

    public function test_re_encrypts_staff_bank_details(): void
    {
        $profile = EmployeeProfile::factory()->create(['bank_account' => '0123456789', 'iban' => 'AE070331234567890123456']);
        $this->switchToNewDataKey();

        $this->artisan('hr:data-key:rotate')->assertSuccessful();

        $this->assertStringStartsWith('vault:test2:', DB::table('employee_profiles')->where('id', $profile->id)->value('bank_account'));
        $this->assertStringStartsWith('vault:test2:', DB::table('employee_profiles')->where('id', $profile->id)->value('iban'));
        $this->assertSame('0123456789', $profile->fresh()->bank_account);
    }

    public function test_compressed_values_stay_compressed_under_the_new_key(): void
    {
        $text = str_repeat('<p style="color:#1f497d">Annual leave policy, section 4</p>', 100);
        DB::table('settings')->insert(['key' => 'large_note', 'value' => app(DataVault::class)->encrypt($text, true), 'created_at' => now(), 'updated_at' => now()]);
        $this->switchToNewDataKey();

        $this->artisan('hr:data-key:rotate')->assertSuccessful();

        $stored = DB::table('settings')->where('key', 'large_note')->value('value');
        $this->assertStringStartsWith('vault:test2:z:', $stored);
        $this->assertSame($text, app(DataVault::class)->decrypt($stored));
    }

    /**
     * A vaulted column missing from the rotation list would stay on a retired, possibly compromised, key forever.
     */
    public function test_every_vaulted_model_column_is_rotated(): void
    {
        $listed = config('hr.vaulted_columns');

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.pathinfo($file, PATHINFO_FILENAME);
            $model = new $class;

            if (! $model instanceof Model) {
                continue;
            }

            foreach ($model->getCasts() as $column => $cast) {
                if (in_array(explode(':', $cast)[0], [Vaulted::class, VaultedJson::class], true)) {
                    $this->assertContains($column, $listed[$model->getTable()] ?? [], "{$model->getTable()}.{$column} is vaulted but not rotated.");
                }
            }
        }
    }

    private function switchToNewDataKey(): void
    {
        config([
            'hr.data_keys' => config('hr.data_keys').',test2:base64:'.base64_encode(str_repeat("\x01", 32)),
            'hr.data_key_id' => 'test2',
        ]);
        $this->app->forgetInstance(DataVault::class);
    }
}
