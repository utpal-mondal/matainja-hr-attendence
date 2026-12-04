<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffProfileDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');
    }

    private function staff(string $code, string $firstName): Staff
    {
        return Staff::create([
            'employee_code' => $code, 'first_name' => $firstName, 'email' => strtolower($firstName).'@example.com',
            'employment_status' => 'active',
        ]);
    }

    /** @return array<string, string> */
    private function details(Staff $projectManager): array
    {
        return [
            'attendance_code' => 'BIO-77',
            'date_of_birth' => '1995-06-15',
            'personal_email' => 'asha.personal@example.com',
            'present_address' => '12 Park Street',
            'permanent_address' => '4 Lake Road',
            'city' => 'Kolkata',
            'zip_code' => '700016',
            'project_manager_id' => (string) $projectManager->id,
            'interview_date' => '2026-10-01',
            'interview_time' => '11:30',
            'payment_mode' => 'bank_transfer',
            'release_date' => '2026-12-31',
            'release_type' => 'normal',
        ];
    }

    public function test_admin_form_saves_the_new_employee_details(): void
    {
        $this->actingAs($this->admin);
        $projectManager = $this->staff('EMP-001', 'Ravi');
        $staff = $this->staff('EMP-002', 'Asha');

        $this->put(route('admin.staff.update', $staff), [
            'first_name' => 'Asha', 'email' => 'asha@example.com', 'employment_status' => 'active',
            ...$this->details($projectManager),
        ])->assertSessionHasNoErrors();

        $staff->refresh();
        $this->assertSame('BIO-77', $staff->attendance_code);
        $this->assertSame('1995-06-15', $staff->date_of_birth->toDateString());
        $this->assertSame('Kolkata', $staff->city);
        $this->assertSame($projectManager->id, $staff->projectManager->id);
        $this->assertSame('11:30', substr($staff->interview_time, 0, 5));
        $this->assertSame('bank_transfer', $staff->payment_mode);
        $this->assertSame('normal', $staff->release_type);

        $this->get(route('admin.staff.edit', $staff))->assertOk()->assertSee('BIO-77')->assertSee('700016');
    }

    public function test_admin_form_rejects_invalid_details(): void
    {
        $this->actingAs($this->admin);
        $this->staff('EMP-001', 'Ravi')->update(['attendance_code' => 'BIO-77']);
        $staff = $this->staff('EMP-002', 'Asha');

        $this->put(route('admin.staff.update', $staff), [
            'first_name' => 'Asha', 'email' => 'asha@example.com', 'employment_status' => 'active',
            'attendance_code' => 'BIO-77',
            'personal_email' => 'not-an-email',
            'payment_mode' => 'gold',
            'release_type' => 'sudden',
            'project_manager_id' => $staff->id,
        ])->assertSessionHasErrors(['attendance_code', 'personal_email', 'payment_mode', 'release_type', 'project_manager_id']);
    }

    public function test_api_accepts_and_returns_the_new_details(): void
    {
        Sanctum::actingAs($this->admin);
        $projectManager = $this->staff('EMP-001', 'Ravi');

        $this->postJson('/api/v1/staff', [
            'employee_code' => 'EMP-002', 'first_name' => 'Asha', 'email' => 'asha@example.com',
            ...$this->details($projectManager),
        ])->assertCreated()
            ->assertJsonPath('data.attendance_code', 'BIO-77')
            ->assertJsonPath('data.date_of_birth', '1995-06-15')
            ->assertJsonPath('data.interview_time', '11:30')
            ->assertJsonPath('data.project_manager.name', 'Ravi')
            ->assertJsonPath('data.release_type', 'normal');
    }
}
