<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Staff;
use App\Models\User;
use App\Services\AllowanceService;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** HR / Super Admin adding and cancelling leave and WFH for an employee via the API (app). */
class StaffLeaveWfhApiTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private Staff $staff;

    private LeaveType $casual;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-24 10:00:00'); // Tuesday
        $this->seed(RolePermissionSeeder::class);
        $this->hr = User::factory()->create(['name' => 'Hema']);
        $this->hr->assignRole('HR Admin');
        Sanctum::actingAs($this->hr);

        $this->casual = LeaveType::create(['name' => 'Casual Leave', 'code' => 'CL', 'paid' => true, 'max_days' => 12]);
        $this->staff = Staff::create(['employee_code' => 'EMP-701', 'first_name' => 'Rina', 'last_name' => 'Sen', 'employment_status' => 'active']);
        app(AllowanceService::class)->set($this->staff, 2026, [$this->casual->id => 12], 10);
    }

    public function test_hr_sets_allowances_and_balances_report_what_is_left(): void
    {
        $unpaid = LeaveType::create(['name' => 'Loss of Pay', 'code' => 'LOP', 'paid' => false]);
        $this->putJson("/api/v1/staff/{$this->staff->id}/allowances", [
            'year' => 2026, 'leave' => [['leave_type_id' => $this->casual->id, 'days' => 5]], 'wfh_days' => 3,
        ])->assertOk()->assertJsonPath('data.wfh.allowed', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'allowances.updated']);

        $rows = collect($this->getJson("/api/v1/leave/balances?staff_id={$this->staff->id}&year=2026")->assertOk()->json('data'))
            ->keyBy('leave_type.name');
        $this->assertEquals(5, $rows['Casual Leave']['entitled']);
        $this->assertEquals(5, $rows['Casual Leave']['available']);
        $this->assertFalse($rows['Loss of Pay']['limited']);
        $this->assertNull($rows['Loss of Pay']['available']);

        $this->getJson("/api/v1/wfh/balance?staff_id={$this->staff->id}&year=2026")->assertOk()
            ->assertJsonPath('data.allowed', 3)->assertJsonPath('data.available', 3);
        $this->assertNotNull($unpaid->id);
    }

    public function test_employees_cannot_apply_once_the_allowance_is_used_up(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Employee');
        $this->staff->update(['user_id' => $user->id]);
        app(AllowanceService::class)->set($this->staff, 2026, [$this->casual->id => 1], 1);
        Sanctum::actingAs($user);

        // Leave: 2 days asked, 1 allowed.
        $this->postJson('/api/v1/leave/requests', ['leave_type_id' => $this->casual->id, 'from_date' => '2026-12-01', 'to_date' => '2026-12-02'])
            ->assertUnprocessable()->assertJsonPath('errors.leave_type_id.0', 'You have only 1 of 1 days of Casual Leave left in 2026.');
        $this->postJson('/api/v1/leave/requests', ['leave_type_id' => $this->casual->id, 'from_date' => '2026-12-01', 'to_date' => '2026-12-01'])
            ->assertCreated();
        $this->postJson('/api/v1/leave/requests', ['leave_type_id' => $this->casual->id, 'from_date' => '2026-12-04', 'to_date' => '2026-12-04'])
            ->assertUnprocessable()->assertJsonPath('errors.leave_type_id.0', 'You have used all your Casual Leave for 2026 (0 of 1 days left).');

        // Unpaid leave has no limit.
        $lop = LeaveType::create(['name' => 'Loss of Pay', 'code' => 'LOP', 'paid' => false]);
        $this->postJson('/api/v1/leave/requests', ['leave_type_id' => $lop->id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-08'])
            ->assertCreated();

        // WFH: Thursday counts; Wednesday (company WFH day) and the weekend don't.
        $this->postJson('/api/v1/wfh/requests', ['from_date' => '2026-11-25', 'to_date' => '2026-11-26', 'reason' => 'Plumber'])
            ->assertCreated();
        $this->getJson('/api/v1/wfh/balance')->assertJsonPath('data.pending', 1)->assertJsonPath('data.available', 0);
        $this->postJson('/api/v1/wfh/requests', ['from_date' => '2026-11-27', 'to_date' => '2026-11-27', 'reason' => 'Again'])
            ->assertUnprocessable()->assertJsonPath('errors.from_date.0', 'You have used all your work from home days for 2026 (0 of 1 left).');

        // No allowance at all.
        $this->getJson('/api/v1/leave/balances')->assertOk();
        Sanctum::actingAs($this->hr);
        $this->putJson("/api/v1/staff/{$this->staff->id}/allowances", ['year' => 2026, 'wfh_days' => 0])->assertOk();
    }

    public function test_weekends_and_holidays_are_not_taken_from_leave_or_wfh(): void
    {
        Holiday::create(['holiday_date' => '2026-12-25', 'name' => 'Christmas', 'type' => 'Public']); // Friday
        Holiday::create(['holiday_date' => '2026-12-24', 'name' => 'Other branch day', 'type' => 'Optional', 'branch_id' => Branch::create(['name' => 'Other', 'code' => 'OT'])->id]);

        // Thu 24 Dec .. Mon 28 Dec: Thu + Mon (Fri is a holiday, Sat / Sun are weekend).
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-12-24', 'to_date' => '2026-12-28',
        ])->assertCreated()->assertJsonPath('data.total_days', '2.0');

        // Only a holiday: nothing to take.
        Holiday::create(['holiday_date' => '2026-12-31', 'name' => 'Year end', 'type' => 'Public']);
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-12-31', 'to_date' => '2026-12-31',
        ])->assertUnprocessable()->assertJsonPath('errors.from_date.0', LeaveService::NO_WORKING_DAY);

        // WFH Mon 21 .. Fri 25 Dec: Mon, Tue, Thu (Wed is everyone's WFH day, Fri a holiday).
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", ['from_date' => '2026-12-21', 'to_date' => '2026-12-25'])->assertCreated();
        $this->getJson("/api/v1/wfh/balance?staff_id={$this->staff->id}")->assertJsonPath('data.used', 3);
    }

    public function test_hr_cannot_add_more_than_the_allowance_and_defaults_fill_only_missing_ones(): void
    {
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-12-01', 'to_date' => '2026-12-31',
        ])->assertUnprocessable()->assertJsonPath('errors.leave_type_id.0', 'Rina Sen has only 12 of 12 days of Casual Leave left in 2026.');

        $new = Staff::create(['employee_code' => 'EMP-703', 'first_name' => 'Nina', 'last_name' => 'Pal', 'employment_status' => 'active']);
        $this->postJson("/api/v1/staff/{$new->id}/wfh", ['from_date' => '2026-11-26', 'to_date' => '2026-11-26'])
            ->assertUnprocessable()->assertJsonPath('errors.from_date.0', 'Nina Pal has no work from home allowance for 2026. Set their allowance first.');

        $this->postJson('/api/v1/allowances/defaults', ['year' => 2026, 'wfh_days' => 6])
            ->assertOk()->assertJsonPath('data.employees', 1);
        $this->getJson("/api/v1/wfh/balance?staff_id={$new->id}")->assertJsonPath('data.allowed', 6);
        $this->getJson("/api/v1/wfh/balance?staff_id={$this->staff->id}")->assertJsonPath('data.allowed', 10); // kept

        Sanctum::actingAs(tap(User::factory()->create())->assignRole('Manager'));
        $this->postJson('/api/v1/allowances/defaults', ['year' => 2026])->assertForbidden();
        $this->putJson("/api/v1/staff/{$new->id}/allowances", ['year' => 2026, 'wfh_days' => 50])->assertForbidden();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function used(): float
    {
        return (float) LeaveBalance::where('staff_id', $this->staff->id)->where('leave_type_id', $this->casual->id)->value('used');
    }

    public function test_hr_adds_approved_leave_that_uses_the_balance_and_can_cancel_it(): void
    {
        $res = $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-26', 'to_date' => '2026-11-27', 'reason' => 'Family function',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.staff_id', $this->staff->id)
            ->assertJsonPath('data.leave_type.name', 'Casual Leave')
            ->assertJsonPath('data.approvals.0.approver_name', 'Hema');
        $this->assertSame(2.0, $this->used());
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.added_by_admin']);

        $id = $res->json('data.id');
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0.0, $this->used());
    }

    public function test_leave_validation_and_overlaps_are_refused(): void
    {
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-27', 'to_date' => '2026-11-26',
        ])->assertUnprocessable()->assertJsonValidationErrors('to_date');

        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-26', 'to_date' => '2026-11-26',
        ])->assertCreated();
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-26', 'to_date' => '2026-11-26',
        ])->assertUnprocessable()->assertJsonValidationErrors('from_date');
    }

    public function test_hr_adds_wfh_that_check_in_honours_and_cancels_it(): void
    {
        $res = $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", [
            'from_date' => '2026-11-26', 'to_date' => '2026-11-27',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('message', 'Rina Sen can work from home from 26 Nov to 27 Nov 2026.');
        $this->assertTrue(app(AttendanceService::class)->isWfhDay($this->staff, '2026-11-27'));

        // Past start and overlaps are refused.
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", ['from_date' => '2026-11-23', 'to_date' => '2026-11-23'])
            ->assertUnprocessable()->assertJsonValidationErrors('from_date');
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", ['from_date' => '2026-11-27', 'to_date' => '2026-11-28'])
            ->assertUnprocessable()->assertJsonValidationErrors('from_date');

        $id = $res->json('data.id');
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertFalse(app(AttendanceService::class)->isWfhDay($this->staff, '2026-11-27'));
    }

    public function test_only_hr_and_super_admin_can_add_and_records_must_belong_to_the_staff(): void
    {
        $other = Staff::create(['employee_code' => 'EMP-702', 'first_name' => 'Ravi', 'last_name' => 'Das', 'employment_status' => 'active']);
        $wfh = $other->wfhRequests()->create(['from_date' => '2026-11-26', 'to_date' => '2026-11-26', 'status' => 'approved']);
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh/{$wfh->id}/cancel")->assertNotFound();

        foreach (['Manager', 'Employee'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);
            Sanctum::actingAs($user);
            $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", ['from_date' => '2026-11-26', 'to_date' => '2026-11-26'])
                ->assertForbidden();
            $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
                'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-26', 'to_date' => '2026-11-26',
            ])->assertForbidden();
        }
    }

    public function test_inactive_staff_get_no_new_leave_or_wfh(): void
    {
        $this->staff->update(['employment_status' => 'resigned']);
        $this->postJson("/api/v1/staff/{$this->staff->id}/wfh", ['from_date' => '2026-11-26', 'to_date' => '2026-11-26'])
            ->assertUnprocessable();
        $this->postJson("/api/v1/staff/{$this->staff->id}/leave", [
            'leave_type_id' => $this->casual->id, 'from_date' => '2026-11-26', 'to_date' => '2026-11-26',
        ])->assertUnprocessable();
    }
}
