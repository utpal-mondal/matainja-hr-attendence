<?php

namespace Tests\Feature;

use App\Models\InAppNotification;
use App\Models\Staff;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HelpdeskRoutingTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $hr;

    private User $manager;

    private User $otherManager;

    private User $employee;

    /** @var array<string, int> */
    private array $cat = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        foreach (['HR', 'Manager', 'Super Admin', 'IT Support'] as $name) {
            $this->cat[$name] = TicketCategory::create(['name' => $name])->id;
        }

        $this->superAdmin = $this->person('Super Admin', 'EMP-1');
        $this->hr = $this->person('HR Admin', 'EMP-2');
        $this->manager = $this->person('Manager', 'EMP-3');
        $this->otherManager = $this->person('Manager', 'EMP-4');
        $this->employee = $this->person('Employee', 'EMP-5', $this->manager->staff->id);
    }

    private function person(string $role, string $code, ?int $managerStaffId = null): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Staff::create([
            'employee_code' => $code, 'first_name' => $role, 'last_name' => $code,
            'employment_status' => 'active', 'user_id' => $user->id, 'manager_id' => $managerStaffId,
        ]);

        return $user->fresh();
    }

    private function raise(string $category, ?User $as = null): int
    {
        Sanctum::actingAs($as ?? $this->employee);

        return $this->postJson('/api/v1/tickets', [
            'subject' => "Need help ($category)",
            'description' => 'Please look into this.',
            'category_id' => $this->cat[$category],
        ])->assertCreated()->json('data.id');
    }

    /** @return list<int> */
    private function visibleIds(User $user, string $box = ''): array
    {
        Sanctum::actingAs($user);

        return collect($this->getJson('/api/v1/tickets'.($box ? "?box=$box" : ''))->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    public function test_manager_category_goes_to_the_raisers_manager(): void
    {
        $id = $this->raise('Manager');

        $this->assertContains($id, $this->visibleIds($this->manager, 'inbox'));
        $this->assertContains($id, $this->visibleIds($this->superAdmin));
        $this->assertNotContains($id, $this->visibleIds($this->otherManager));
        $this->assertNotContains($id, $this->visibleIds($this->hr));
        $this->assertContains($id, $this->visibleIds($this->employee, 'mine'));
        $this->assertNotContains($id, $this->visibleIds($this->employee, 'inbox'));

        $this->assertSame(1, InAppNotification::where('user_id', $this->manager->id)->where('type', 'ticket')->count());
        $this->assertSame(0, InAppNotification::where('user_id', $this->hr->id)->count());
    }

    public function test_hr_category_goes_to_hr_and_super_admin_not_managers(): void
    {
        $id = $this->raise('HR');
        $it = $this->raise('IT Support');

        $this->assertContains($id, $this->visibleIds($this->hr));
        $this->assertContains($it, $this->visibleIds($this->hr));
        $this->assertContains($id, $this->visibleIds($this->superAdmin));
        $this->assertNotContains($id, $this->visibleIds($this->manager));

        $this->assertSame(2, InAppNotification::where('user_id', $this->hr->id)->count());
        $this->assertSame(0, InAppNotification::where('user_id', $this->manager->id)->count());
    }

    public function test_super_admin_category_is_hidden_from_hr(): void
    {
        $id = $this->raise('Super Admin');

        $this->assertContains($id, $this->visibleIds($this->superAdmin));
        $this->assertNotContains($id, $this->visibleIds($this->hr));
        $this->assertNotContains($id, $this->visibleIds($this->manager));
        $this->assertSame(0, InAppNotification::where('user_id', $this->hr->id)->count());
    }

    public function test_manager_ticket_without_a_manager_falls_back_to_hr(): void
    {
        $id = $this->raise('Manager', $this->otherManager);

        $this->assertContains($id, $this->visibleIds($this->hr));
        $this->assertSame(1, InAppNotification::where('user_id', $this->hr->id)->count());
    }

    public function test_manager_can_reply_and_resolve_and_employee_sees_it(): void
    {
        $id = $this->raise('Manager');

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/tickets/$id/comments", ['comment' => 'On it.'])->assertCreated();
        $this->assertSame('in_progress', Ticket::find($id)->status);
        $this->postJson("/api/v1/tickets/$id/status", ['status' => 'waiting_for_employee'])->assertOk();

        Sanctum::actingAs($this->employee);
        $this->postJson("/api/v1/tickets/$id/comments", ['comment' => 'Here are the details.'])->assertCreated();
        $this->assertSame('in_progress', Ticket::find($id)->status);
        // The raiser cannot resolve their own ticket ...
        $this->postJson("/api/v1/tickets/$id/status", ['status' => 'resolved'])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/tickets/$id/status", ['status' => 'resolved'])->assertOk();

        Sanctum::actingAs($this->employee);
        $row = collect($this->getJson('/api/v1/tickets')->json('data'))->firstWhere('id', $id);
        $this->assertSame('resolved', $row['status']);
        $this->assertCount(2, $row['comments']);
        $this->assertSame($this->manager->id, $row['comments'][0]['user_id']);
        $this->assertSame('manager', $row['routed_to']);

        $this->assertGreaterThan(0, InAppNotification::where('user_id', $this->employee->id)->where('type', 'ticket')->count());
    }

    public function test_outsiders_cannot_touch_a_ticket(): void
    {
        $id = $this->raise('Manager');

        Sanctum::actingAs($this->otherManager);
        $this->getJson("/api/v1/tickets/$id")->assertNotFound();
        $this->postJson("/api/v1/tickets/$id/comments", ['comment' => 'Hi'])->assertNotFound();
        $this->postJson("/api/v1/tickets/$id/status", ['status' => 'resolved'])->assertNotFound();
        $this->postJson("/api/v1/tickets/$id/close")->assertNotFound();

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/tickets/$id/status", ['status' => 'resolved'])->assertNotFound();
    }
}
