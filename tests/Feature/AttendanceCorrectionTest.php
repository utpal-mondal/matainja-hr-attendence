<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private Staff $staff;

    private User $employee;

    private User $admin;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-24 10:00:00'); // Tuesday
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');

        $this->employee = User::factory()->create();
        $this->employee->assignRole('Employee');

        $this->shift = Shift::create(['name' => 'General', 'start_time' => '09:30', 'end_time' => '18:30', 'grace_minutes' => 15]);
        $this->staff = Staff::create([
            'employee_code' => 'EMP-601', 'first_name' => 'Rina', 'last_name' => 'Sen',
            'employment_status' => 'active', 'user_id' => $this->employee->id,
        ]);
        $this->staff->shiftAssignments()->create(['shift_id' => $this->shift->id, 'effective_from' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function submit(string $date, ?string $in, ?string $out): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->employee);

        return $this->postJson('/api/v1/attendance/corrections', [
            'work_date' => $date,
            'requested_values' => ['check_in_at' => $in, 'check_out_at' => $out],
            'reason' => 'Forgot to punch on time',
        ]);
    }

    private function approve(int $id): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson("/api/v1/attendance/corrections/{$id}/approve");
    }

    public function test_approving_an_on_time_correction_marks_the_day_present_with_shift_and_worked_minutes(): void
    {
        // An absent day (no punch) gets a full correction.
        Attendance::create(['staff_id' => $this->staff->id, 'work_date' => '2026-11-23', 'status' => 'absent']);

        $id = $this->submit('2026-11-23', '2026-11-23T09:25:00Z', '2026-11-23T18:45:00Z')->assertCreated()->json('data.id');
        $this->approve($id)->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('present', $day->status);
        $this->assertSame('correction', $day->source);
        $this->assertSame($this->shift->id, $day->shift_id);
        $this->assertSame(0, (int) $day->late_minutes);
        $this->assertSame(560, (int) $day->worked_minutes);
        $this->assertSame(20, (int) $day->overtime_minutes);
        $this->assertSame($day->id, AttendanceCorrectionRequest::find($id)->attendance_id);
    }

    public function test_a_corrected_check_in_after_the_grace_period_is_late(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T10:00:00Z', '2026-11-23T18:30:00Z')->assertCreated()->json('data.id');
        $this->approve($id)->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('late', $day->status);
        $this->assertSame(15, (int) $day->late_minutes);
        $this->assertSame(510, (int) $day->worked_minutes);
    }

    public function test_correcting_a_late_punch_to_on_time_clears_late(): void
    {
        Attendance::create([
            'staff_id' => $this->staff->id, 'work_date' => '2026-11-23', 'status' => 'late', 'late_minutes' => 40,
            'check_in_at' => '2026-11-23 10:25:00',
        ]);

        // Only the missing check-out plus the right check-in.
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');
        $this->approve($id)->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('present', $day->status);
        $this->assertSame(0, (int) $day->late_minutes);
        $this->assertSame(540, (int) $day->worked_minutes);
    }

    public function test_a_correction_on_the_wfh_weekday_is_wfh(): void
    {
        $id = $this->submit('2026-11-18', '2026-11-18T10:30:00Z', '2026-11-18T18:30:00Z')->json('data.id'); // Wednesday
        $this->approve($id)->assertOk();

        $this->assertSame('wfh', Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-18')->value('status'));
    }

    public function test_a_missed_check_out_can_be_corrected_alone_and_keeps_the_check_in(): void
    {
        Attendance::create([
            'staff_id' => $this->staff->id, 'work_date' => '2026-11-23', 'status' => 'late',
            'check_in_at' => '2026-11-23 10:00:00',
        ]);

        $id = $this->submit('2026-11-23', null, '2026-11-23T18:30:00Z')->assertCreated()->json('data.id');
        $this->assertSame(['check_out_at' => '2026-11-23T18:30:00Z'], AttendanceCorrectionRequest::find($id)->requested_values);
        $this->approve($id)->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('2026-11-23 10:00', $day->check_in_at->format('Y-m-d H:i'));
        $this->assertSame('2026-11-23 18:30', $day->check_out_at->format('Y-m-d H:i'));
        $this->assertSame('late', $day->status);
        $this->assertSame(510, (int) $day->worked_minutes);
    }

    public function test_only_the_check_in_can_be_corrected_and_keeps_the_check_out(): void
    {
        Attendance::create([
            'staff_id' => $this->staff->id, 'work_date' => '2026-11-23', 'status' => 'late',
            'check_in_at' => '2026-11-23 11:00:00', 'check_out_at' => '2026-11-23 18:30:00',
        ]);

        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', null)->assertCreated()->json('data.id');
        $this->approve($id)->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('2026-11-23 09:30', $day->check_in_at->format('Y-m-d H:i'));
        $this->assertSame('2026-11-23 18:30', $day->check_out_at->format('Y-m-d H:i'));
        $this->assertSame('present', $day->status);
    }

    public function test_a_check_out_alone_needs_a_recorded_check_in(): void
    {
        $this->submit('2026-11-23', null, '2026-11-23T18:30:00Z')
            ->assertStatus(422)
            ->assertJsonValidationErrors('requested_values.check_in_at');
    }

    public function test_a_check_in_alone_must_be_before_the_recorded_check_out(): void
    {
        Attendance::create([
            'staff_id' => $this->staff->id, 'work_date' => '2026-11-23', 'status' => 'present',
            'check_in_at' => '2026-11-23 09:30:00', 'check_out_at' => '2026-11-23 13:00:00',
        ]);

        $this->submit('2026-11-23', '2026-11-23T14:00:00Z', null)
            ->assertStatus(422)
            ->assertJsonValidationErrors('requested_values.check_out_at');
    }

    public function test_check_out_must_be_after_check_in(): void
    {
        $this->submit('2026-11-23', '2026-11-23T18:00:00Z', '2026-11-23T09:00:00Z')
            ->assertStatus(422)
            ->assertJsonValidationErrors('requested_values.check_out_at');
    }

    public function test_times_in_the_future_cannot_be_requested(): void
    {
        // Now is 2026-11-24 10:00 UTC: today is allowed, but not a later time.
        $this->submit('2026-11-24', '2026-11-24T11:00:00Z', null)
            ->assertStatus(422)
            ->assertJsonValidationErrors('requested_values.check_in_at');
        $this->submit('2026-11-24', '2026-11-24T09:30:00Z', '2026-11-24T18:30:00Z')
            ->assertStatus(422)
            ->assertJsonValidationErrors('requested_values.check_out_at');

        $this->assertSame(0, AttendanceCorrectionRequest::count());
    }

    public function test_approver_can_change_the_times_before_approving(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/attendance/corrections/{$id}/approve", [
            'approved_values' => ['check_in_at' => '2026-11-23T10:00:00Z', 'check_out_at' => '2026-11-23T18:00:00Z'],
        ])->assertOk();

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('late', $day->status);
        $this->assertSame(15, (int) $day->late_minutes);
        $this->assertSame(480, (int) $day->worked_minutes);

        $correction = AttendanceCorrectionRequest::find($id);
        $this->assertSame('approved', $correction->status);
        $this->assertSame('2026-11-23T09:30:00Z', $correction->requested_values['check_in_at']);
        $this->assertSame('2026-11-23T10:00:00Z', $correction->approved_values['check_in_at']);
    }

    public function test_approving_without_changes_applies_the_requested_times(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');
        $this->approve($id)->assertOk();

        $correction = AttendanceCorrectionRequest::find($id);
        $this->assertSame($correction->requested_values, $correction->approved_values);
    }

    public function test_approver_cannot_set_a_future_time(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/attendance/corrections/{$id}/approve", [
            'approved_values' => ['check_out_at' => '2026-11-25T18:00:00Z'],
        ])->assertStatus(422)->assertJsonValidationErrors('approved_values.check_out_at');

        $this->assertSame('pending', AttendanceCorrectionRequest::find($id)->status);
    }

    public function test_admin_panel_approval_applies_edited_office_times(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');

        $this->actingAs($this->admin)
            ->post("/admin/approvals/correction/{$id}/approve", ['check_in_at' => '2026-11-23T10:00', 'check_out_at' => '2026-11-23T18:00'])
            ->assertSessionHas('success');

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('2026-11-23 10:00:00', $day->check_in_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-23 18:00:00', $day->check_out_at->format('Y-m-d H:i:s'));
        $this->assertSame('approved', AttendanceCorrectionRequest::find($id)->status);
    }

    public function test_admin_panel_rejects_future_or_reversed_times(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');
        $this->actingAs($this->admin);

        $this->post("/admin/approvals/correction/{$id}/approve", ['check_in_at' => '2026-11-24T11:00', 'check_out_at' => null])
            ->assertSessionHasErrors('check_in_at');
        $this->post("/admin/approvals/correction/{$id}/approve", ['check_in_at' => '2026-11-23T18:00', 'check_out_at' => '2026-11-23T09:00'])
            ->assertSessionHasErrors('check_out_at');

        $this->assertSame('pending', AttendanceCorrectionRequest::find($id)->status);
    }

    private function lockPayroll(string $status = 'locked'): PayrollRun
    {
        return PayrollRun::create(['year' => 2026, 'month' => 11, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => $status]);
    }

    public function test_no_correction_can_be_requested_for_a_month_with_locked_payroll(): void
    {
        $this->lockPayroll();

        $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')
            ->assertStatus(422)
            ->assertJsonValidationErrors('work_date');
        $this->assertSame(0, AttendanceCorrectionRequest::count());
    }

    public function test_a_manager_cannot_approve_a_correction_once_payroll_is_locked_but_can_reject(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');
        $this->lockPayroll();

        $manager = User::factory()->create();
        $manager->assignRole('Manager');
        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/attendance/corrections/{$id}/approve")->assertStatus(422)->assertJsonValidationErrors('work_date');
        $this->assertSame('pending', AttendanceCorrectionRequest::find($id)->status);
        $this->assertSame(0, Attendance::count());

        $this->postJson("/api/v1/attendance/corrections/{$id}/reject", ['comment' => 'Payroll already locked'])->assertOk();
    }

    public function test_an_admin_can_still_approve_and_edit_a_correction_once_payroll_is_paid(): void
    {
        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->json('data.id');
        $this->lockPayroll('paid');

        $this->actingAs($this->admin)->get('/admin/approvals?kind=correction')->assertSee('Payroll paid')->assertSee('Approve');
        $this->post("/admin/approvals/correction/{$id}/approve", ['check_in_at' => '2026-11-23T09:45', 'check_out_at' => '2026-11-23T18:00'])
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'payroll is paid'));

        $day = Attendance::where('staff_id', $this->staff->id)->whereDate('work_date', '2026-11-23')->sole();
        $this->assertSame('2026-11-23 09:45:00', $day->check_in_at->format('Y-m-d H:i:s'));
        $this->assertSame('approved', AttendanceCorrectionRequest::find($id)->status);
    }

    public function test_corrections_work_again_after_payroll_is_reopened(): void
    {
        $run = $this->lockPayroll();
        $run->update(['status' => 'draft']);

        $id = $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->assertCreated()->json('data.id');
        $this->approve($id)->assertOk();
    }

    public function test_only_one_pending_request_per_day(): void
    {
        $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')->assertCreated();
        $this->submit('2026-11-23', '2026-11-23T09:30:00Z', '2026-11-23T18:30:00Z')
            ->assertStatus(422)
            ->assertJsonValidationErrors('work_date');
    }
}
