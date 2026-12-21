<?php

namespace Tests\Feature\Team;

use App\Auth\Role;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\User;
use App\Team\Departments;
use App\Team\TeamActionDenied;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * The rules of departments: one department per person, a head who belongs to what they head, archiving that empties
 * a department, starting from the roles without moving anyone, and an audit entry for every change.
 */
class DepartmentsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function departments(): Departments
    {
        return app(Departments::class);
    }

    private function admin(): User
    {
        return User::factory()->role(Role::Administrator)->create();
    }

    public function test_a_department_is_created_and_renamed_with_a_unique_name(): void
    {
        $admin = $this->admin();
        $department = $this->departments()->create('  Commercial   team ', $admin);

        $this->assertSame('Commercial team', $department->name);
        $this->assertSame(1, $department->sort_order);
        $this->assertSame(2, $this->departments()->create('Finance', $admin)->sort_order);
        $this->assertDatabaseHas('audit_logs', ['action' => 'department_created', 'entity_type' => 'department', 'entity_id' => (string) $department->id, 'user_id' => $admin->id]);

        $this->departments()->rename($department, 'Sales', $admin);
        $this->assertSame('Sales', $department->fresh()->name);
        $this->assertSame(['name' => 'Commercial team'], array_intersect_key(AuditLog::query()->where('action', 'department_updated')->sole()->before, ['name' => true]));

        $this->assertDenied(fn () => $this->departments()->create('sales', $admin), 'A department is already called "Sales".');
        $this->assertDenied(fn () => $this->departments()->create('X', $admin), 'Give the department a name of at least 2 characters.');
        $this->assertDenied(fn () => $this->departments()->create(str_repeat('a', 81), $admin), 'Keep the department name to 80 characters or fewer.');

        $this->departments()->archive($department, $admin);
        $this->assertDenied(fn () => $this->departments()->create('Sales', $admin), 'An archived department is already called "Sales". Restore it instead.');
    }

    public function test_the_head_is_an_active_staff_member_placed_in_the_department(): void
    {
        $admin = $this->admin();
        $finance = Department::factory()->create(['name' => 'Finance']);
        $sales = Department::factory()->create(['name' => 'Sales']);
        $maya = User::factory()->role(Role::Manager)->inDepartment($sales)->create(['name' => 'Maya']);

        $this->departments()->setHead($finance, $maya, $admin);

        $this->assertSame($maya->id, $finance->fresh()->head_user_id);
        $this->assertSame($finance->id, $maya->fresh()->department_id, 'The head is moved into the department they head.');
        $entry = AuditLog::query()->where('action', 'department_head_changed')->sole();
        $this->assertSame(['head_user_id' => $maya->id, 'second_head_user_id' => null], $entry->after);
        $this->assertSame($sales->id, $entry->context['moved_from_department_id']);

        $this->assertDenied(fn () => $this->departments()->setHead($sales, $maya->fresh(), $admin), 'Maya heads Finance. Choose another head for Finance first.');
        $this->assertDenied(fn () => $this->departments()->setHead($sales, User::factory()->inactive()->create(['name' => 'Gone']), $admin), 'Gone is disabled, so they cannot belong to a department.');
        $this->assertDenied(fn () => $this->departments()->setHead($sales, User::factory()->role(Role::MachineService)->create(['name' => 'Door Scanner']), $admin), 'Door Scanner is a system account, so they cannot belong to a department.');

        $this->departments()->setHead($finance, null, $admin);
        $this->assertNull($finance->fresh()->head_user_id);
        $this->assertSame($finance->id, $maya->fresh()->department_id, 'Clearing the head leaves them a member.');
    }

    public function test_a_department_can_have_a_second_head(): void
    {
        $admin = $this->admin();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $finance = Department::factory()->create(['name' => 'Finance']);
        $maya = User::factory()->role(Role::Manager)->create(['name' => 'Maya']);
        $noor = User::factory()->role(Role::Manager)->inDepartment($finance)->create(['name' => 'Noor']);

        $this->assertDenied(fn () => $this->departments()->setSecondHead($sales, $noor, $admin), 'Choose the head of Sales before a second one.');
        $this->departments()->setHead($sales, $maya, $admin);
        $this->assertDenied(fn () => $this->departments()->setSecondHead($sales, $maya, $admin), 'Maya already heads Sales. Choose someone else as the second head.');

        $this->departments()->setSecondHead($sales, $noor, $admin);
        $this->assertSame($noor->id, $sales->fresh()->second_head_user_id);
        $this->assertSame($sales->id, $noor->fresh()->department_id, 'The second head moves into the department.');
        $this->assertSame($noor->id, AuditLog::query()->where('action', 'department_head_changed')->latest('id')->first()->after['second_head_user_id']);

        $this->assertDenied(fn () => $this->departments()->setHead($finance, $noor->fresh(), $admin), 'Noor heads Sales. Choose another head for Sales first.');
        $this->assertDenied(fn () => $this->departments()->setMembers($sales, [$maya->id], $admin), 'Noor heads Sales, so they stay in it. Choose another head first.');
        $this->assertDenied(fn () => $this->departments()->setHead($sales, null, $admin), 'Sales has a second head. Make them the head, or remove them as second head first.');

        $this->departments()->setHead($sales, $noor->fresh(), $admin);
        $this->assertSame([$noor->id, null], [$sales->fresh()->head_user_id, $sales->fresh()->second_head_user_id], 'Becoming the head ends being the second one.');

        $this->departments()->setSecondHead($sales, $maya->fresh(), $admin);
        $this->departments()->archive($sales, $admin);
        $this->assertNull($sales->fresh()->second_head_user_id);
    }

    public function test_members_are_set_and_a_person_belongs_to_one_department_only(): void
    {
        $admin = $this->admin();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $ops = Department::factory()->create(['name' => 'Operations']);
        $sami = User::factory()->role(Role::Employee)->inDepartment($ops)->create(['name' => 'Sami']);
        $sara = User::factory()->role(Role::Employee)->create(['name' => 'Sara']);
        $stays = User::factory()->role(Role::Employee)->inDepartment($ops)->create(['name' => 'Omar']);

        $change = $this->departments()->setMembers($sales, [$sami->id, (string) $sara->id, $sara->id], $admin);

        $this->assertEqualsCanonicalizing([$sami->id, $sara->id], $change['added']);
        $this->assertSame([$sami->id => $ops->id], $change['moved']);
        $this->assertSame($sales->id, $sami->fresh()->department_id, 'Moved, not copied: one department per person.');
        $this->assertSame($ops->id, $stays->fresh()->department_id);
        $entry = AuditLog::query()->where('action', 'department_members_changed')->sole();
        $this->assertSame([], $entry->before['member_ids']);
        $this->assertEqualsCanonicalizing([$sami->id, $sara->id], $entry->after['member_ids']);
        $this->assertSame([(string) $sami->id => $ops->id], $entry->context['moved_from']);

        $change = $this->departments()->setMembers($sales, [$sara->id], $admin);
        $this->assertSame([$sami->id], $change['removed']);
        $this->assertNull($sami->fresh()->department_id);

        $this->assertSame(['added' => [], 'removed' => [], 'moved' => []], $this->departments()->setMembers($sales, [$sara->id], $admin), 'No change, no audit entry.');
        $this->assertSame(2, AuditLog::query()->where('action', 'department_members_changed')->count());
    }

    public function test_members_refuse_the_head_leaving_and_another_head_joining(): void
    {
        $admin = $this->admin();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $ops = Department::factory()->create(['name' => 'Operations']);
        $head = User::factory()->role(Role::Manager)->create(['name' => 'Hana']);
        $opsHead = User::factory()->role(Role::Manager)->create(['name' => 'Omar']);
        $this->departments()->setHead($sales, $head, $admin);
        $this->departments()->setHead($ops, $opsHead, $admin);

        $this->assertDenied(fn () => $this->departments()->setMembers($sales->fresh(), [], $admin), 'Hana heads Sales, so they stay in it. Choose another head first.');
        $this->assertDenied(fn () => $this->departments()->setMembers($sales->fresh(), [$head->id, $opsHead->id], $admin), 'Omar heads Operations. Choose another head for Operations first.');
        $this->assertDenied(fn () => $this->departments()->setMembers($sales->fresh(), [$head->id, 999999], $admin), 'Someone on the list is no longer on the team. Reload the page and try again.');
        $this->assertDenied(fn () => $this->departments()->move($head->fresh(), null, $admin), 'Hana heads Sales, so they stay in it. Choose another head first.');
    }

    public function test_one_person_is_moved_and_audited(): void
    {
        $admin = $this->admin();
        $sales = Department::factory()->create();
        $person = User::factory()->role(Role::Employee)->create();

        $this->departments()->move($person, $sales, $admin);
        $this->assertSame($sales->id, $person->fresh()->department_id);

        $this->departments()->move($person->fresh(), null, $admin);
        $this->assertNull($person->fresh()->department_id);
        $this->assertSame([['department_id' => null], ['department_id' => $sales->id]], [
            AuditLog::query()->where('action', 'department_members_changed')->orderBy('id')->first()->before,
            AuditLog::query()->where('action', 'department_members_changed')->orderBy('id')->first()->after,
        ]);
    }

    public function test_archiving_unassigns_the_members_and_restoring_brings_it_back_empty(): void
    {
        $admin = $this->admin();
        $sales = Department::factory()->create(['name' => 'Sales']);
        $head = User::factory()->role(Role::Manager)->create();
        $member = User::factory()->role(Role::Employee)->inDepartment($sales)->create();
        $this->departments()->setHead($sales, $head, $admin);

        $this->departments()->archive($sales->fresh(), $admin);

        $sales->refresh();
        $this->assertTrue($sales->isArchived());
        $this->assertNull($sales->head_user_id);
        $this->assertNull($member->fresh()->department_id);
        $this->assertNull($head->fresh()->department_id);
        $entry = AuditLog::query()->where('action', 'department_archived')->sole();
        $this->assertEqualsCanonicalizing([$head->id, $member->id], $entry->before['member_ids']);

        $this->assertDenied(fn () => $this->departments()->archive($sales, $admin), 'Sales is already archived.');
        $this->assertDenied(fn () => $this->departments()->setMembers($sales, [$member->id], $admin), 'Sales is archived. Restore it before changing its members.');
        $this->assertDenied(fn () => $this->departments()->setHead($sales, $member, $admin), 'Sales is archived. Restore it before choosing its head.');

        $this->departments()->restore($sales, $admin);
        $this->assertFalse($sales->fresh()->isArchived());
        $this->assertSame(0, $sales->members()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'department_restored', 'entity_id' => (string) $sales->id]);
        $this->assertDenied(fn () => $this->departments()->restore($sales->fresh(), $admin), 'Sales is not archived.');
    }

    public function test_departments_are_reordered_only_as_a_whole(): void
    {
        $admin = $this->admin();
        $first = $this->departments()->create('First', $admin);
        $second = $this->departments()->create('Second', $admin);
        $third = $this->departments()->create('Third', $admin);

        $this->departments()->reorder([$third->id, $first->id, $second->id], $admin);

        $this->assertSame([$third->id, $first->id, $second->id], Department::query()->active()->ordered()->pluck('id')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'department_updated', 'entity_type' => 'department', 'entity_id' => null]);
        $this->assertDenied(fn () => $this->departments()->reorder([$first->id, $second->id], $admin), 'The departments have changed since the page loaded. Reload the page and try again.');
    }

    private function assertDenied(callable $change, string $message): void
    {
        try {
            $change();
            $this->fail('Expected the change to be refused: '.$message);
        } catch (TeamActionDenied $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
