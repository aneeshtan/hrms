<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\Links\LinkPayloads;
use App\Hr\Links\Links;
use App\Hr\Links\LinkSync;
use App\Jobs\Hr\SyncLinkedInstall;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLink;
use App\Models\HrLinkFigure;
use App\Models\HrLinkLeave;
use App\Models\HrLinkOrgUnit;
use App\Models\HrLinkPay;
use App\Models\HrLinkPerson;
use App\Models\HrLinkSyncLog;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Hr\Concerns\LinksTwoInstalls;
use Tests\TestCase;

/**
 * What a subsidiary sends its head office: nothing until a switch is on, only what each switch covers, pay only when
 * both installs agreed (two people each side), and a sync that can run again without doubling anything and whose
 * nightly full run removes what is gone at the subsidiary.
 */
class LinkSyncTest extends TestCase
{
    use LazilyRefreshDatabase;
    use LinksTwoInstalls;

    private HrLink $hoLink;

    private HrLink $subLink;

    /** @var list<User> */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTwoInstalls();
        [$this->hoLink, $this->subLink] = $this->pair();

        $company = HrCompany::factory()->create(['name' => 'SAMPLE Trading', 'country' => 'AE']);

        foreach (['SAMPLE Amal', 'SAMPLE Bilal', 'SAMPLE Chen'] as $name) {
            $person = User::factory()->role(Role::Employee)->create(['name' => $name]);
            EmployeeProfile::factory()->create(['user_id' => $person->id, 'company_id' => $company->id, 'joined_on' => '2025-03-01', 'designation' => 'Clerk']);
            EmployeePay::factory()->create(['user_id' => $person->id]);
            $this->staff[] = $person;
        }

        LeaveRequest::factory()->approved()->create(['user_id' => $this->staff[0]->id]);
    }

    public function test_nothing_leaves_until_a_switch_is_on(): void
    {
        $result = $this->sync(true);

        $this->assertNull($result['error']);
        $this->assertSame(0, $result['sent']);
        $this->assertSame(0, HrLinkPerson::query()->count() + HrLinkOrgUnit::query()->count() + HrLinkFigure::query()->count() + HrLinkLeave::query()->count() + HrLinkPay::query()->count());
        $this->assertNotNull($this->hoLink->fresh()->last_sync_at);
    }

    public function test_each_switch_sends_only_its_own_data(): void
    {
        $this->share(['share_directory' => true]);
        $this->sync(true);

        $this->assertSame(['SAMPLE Amal', 'SAMPLE Bilal', 'SAMPLE Chen'], HrLinkPerson::query()->where('name', 'like', 'SAMPLE%')->orderBy('name')->pluck('name')->all());
        $this->assertSame(0, HrLinkOrgUnit::query()->count());
        $this->assertSame(0, HrLinkFigure::query()->count());
        $this->assertSame(0, HrLinkLeave::query()->count());
        $this->assertSame(0, HrLinkPay::query()->count());
        $this->assertTrue($this->hoLink->fresh()->share_directory);

        $this->share(['share_directory' => false, 'share_org' => true]);
        $this->sync(true);

        $this->assertSame(0, HrLinkPerson::query()->count(), 'Turning the directory off removes it at the head office.');
        $this->assertTrue(HrLinkOrgUnit::query()->where('name', 'SAMPLE Trading')->exists());
        $this->assertSame(12, HrLinkFigure::query()->where('company_external_id', (string) HrCompany::query()->where('name', 'SAMPLE Trading')->value('id'))->count());
        $this->assertSame(0, HrLinkLeave::query()->count());

        $this->share(['share_org' => false, 'share_leave' => true]);
        $this->sync(true);

        $this->assertSame(0, HrLinkOrgUnit::query()->count() + HrLinkFigure::query()->count());
        $this->assertSame(1, HrLinkLeave::query()->where('status', 'approved')->count());
        $this->assertSame(0, HrLinkPay::query()->count());
    }

    public function test_the_head_office_cannot_change_what_a_subsidiary_shares(): void
    {
        $this->expectException(LeaveDenied::class);
        app(Links::class)->setSharing($this->hoLink, ['share_directory' => true], $this->hoAdmin);
    }

    public function test_pay_crosses_only_when_both_sides_switched_it_on_with_two_people_each(): void
    {
        $secondSubPayPerson = User::factory()->role(Role::Administrator)->create();
        $secondHoPayPerson = User::factory()->role(Role::Administrator)->create();
        $hrWithoutPay = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($hrWithoutPay)->create();
        $links = app(Links::class);

        $this->assertDenied(fn () => $links->requestPay($this->subLink, $hrWithoutPay));
        $links->requestPay($this->subLink, $this->subAdmin);
        $this->assertDenied(fn () => $links->approvePay($this->subLink->fresh(), $this->subAdmin));
        $this->assertFalse($this->subLink->fresh()->share_pay);
        $this->as('sub', fn () => $links->approvePay($this->subLink->fresh(), $secondSubPayPerson));
        $this->assertTrue($this->subLink->fresh()->share_pay);

        $this->sync(true);
        $this->assertSame(0, HrLinkPay::query()->count(), 'The head office has not accepted pay yet.');
        $this->assertTrue($this->hoLink->fresh()->share_pay);
        $this->assertFalse($this->subLink->fresh()->accept_pay);

        $links->requestPay($this->hoLink, $this->hoAdmin);
        $this->assertDenied(fn () => $links->approvePay($this->hoLink->fresh(), $this->hoAdmin));
        $links->approvePay($this->hoLink->fresh(), $secondHoPayPerson);
        $this->assertTrue($this->hoLink->fresh()->accept_pay);
        $this->assertSame(['accept_pay', 'share_pay'], AuditLog::query()->where('action', 'hr_link_sharing_changed')->get()
            ->map(fn ($log) => $log->after['switch'] ?? null)->filter(fn ($switch) => str_ends_with((string) $switch, '_pay'))->sort()->values()->all());

        $this->sync(true);
        $this->assertTrue($this->subLink->fresh()->accept_pay);
        $this->assertSame(3, HrLinkPay::query()->where('link_id', $this->hoLink->id)->where('kind', HrLinkPay::COMPONENTS)->count());
        $this->assertSame(3000.0, (float) HrLinkPay::query()->where('external_id', (string) $this->staff[0]->id)->sole()->data['basic']);

        $links->payOff($this->hoLink->fresh(), $this->hoAdmin);
        $this->assertSame(0, HrLinkPay::query()->count(), 'Pay received is erased when the head office stops accepting it.');
        $this->sync(true);
        $this->assertSame(0, HrLinkPay::query()->count());
    }

    public function test_syncing_twice_changes_nothing_and_the_full_run_removes_what_is_gone(): void
    {
        $this->share(['share_directory' => true]);
        $this->sync(true);
        $count = HrLinkPerson::query()->count();
        $this->sync(true);
        $this->sync(false);
        $this->sync(false);

        $this->assertSame($count, HrLinkPerson::query()->count());
        $this->assertSame(1, HrLinkPerson::query()->where('external_id', (string) $this->staff[1]->id)->count());

        $this->staff[1]->forceFill(['name' => 'SAMPLE Bilal Renamed'])->save();
        $this->travel(5)->minutes();
        $this->sync(false);
        $this->assertSame('SAMPLE Bilal Renamed', HrLinkPerson::query()->where('external_id', (string) $this->staff[1]->id)->value('name'));

        $this->staff[2]->forceFill(['role' => Role::from(LinkPayloads::machineRoles()[0])])->save();
        $this->sync(false);
        $this->assertTrue(HrLinkPerson::query()->where('external_id', (string) $this->staff[2]->id)->exists(), 'A changes run does not delete.');

        $this->sync(true);
        $this->assertFalse(HrLinkPerson::query()->where('external_id', (string) $this->staff[2]->id)->exists(), 'The full run removes it.');
        $this->assertSame($count - 1, HrLinkPerson::query()->count());
        $this->assertTrue(HrLinkSyncLog::query()->where('link_id', $this->hoLink->id)->where('direction', HrLinkSyncLog::RECEIVED)->exists());
    }

    public function test_a_failed_sync_is_logged_and_never_throws(): void
    {
        $this->share(['share_directory' => true]);
        $this->hoLink->forceFill(['secret' => str_repeat('9', 64)])->save();

        $result = $this->sync(false);

        $this->assertNotNull($result['error']);
        $this->assertSame(HrLinkSyncLog::FAILED, HrLinkSyncLog::query()->where('link_id', $this->subLink->id)->latest('id')->value('result'));
        $this->assertSame([], (array) $this->subLink->fresh()->cursors);
        $this->actingAsStaff($this->subAdmin)->get(route('hr.links.show', $this->subLink))->assertOk()->assertSee('Failed');
    }

    public function test_sync_now_starts_a_full_sync_and_the_command_queues_every_connected_link(): void
    {
        $this->actingAsStaff($this->subAdmin)->post(route('hr.links.sync', $this->subLink))->assertRedirect();
        Queue::assertPushed(SyncLinkedInstall::class, fn ($job): bool => $job->linkId === $this->subLink->id && $job->full);

        $this->artisan('hr:links-sync')->assertSuccessful();
        Queue::assertPushed(SyncLinkedInstall::class, fn ($job): bool => $job->linkId === $this->subLink->id && ! $job->full);
        Queue::assertNotPushed(SyncLinkedInstall::class, fn ($job): bool => $job->linkId === $this->hoLink->id);
    }

    /** @param  array<string, bool>  $switches */
    private function share(array $switches): void
    {
        $this->as('sub', fn () => app(Links::class)->setSharing($this->subLink->fresh(), $switches + [
            'share_org' => $this->subLink->fresh()->share_org,
            'share_directory' => $this->subLink->fresh()->share_directory,
            'share_leave' => $this->subLink->fresh()->share_leave,
        ], $this->subAdmin));
    }

    /** @return array{sent: int, error: string|null} */
    private function sync(bool $full): array
    {
        return $this->as('sub', fn (): array => app(LinkSync::class)->run($this->subLink->fresh(), $full));
    }

    private function assertDenied(\Closure $change): void
    {
        try {
            $change();
            $this->fail('The change was allowed.');
        } catch (LeaveDenied) {
            $this->addToAssertionCount(1);
        }
    }
}
