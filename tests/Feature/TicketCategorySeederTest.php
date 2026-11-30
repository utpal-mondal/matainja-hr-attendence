<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Database\Seeders\TicketCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TicketCategorySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_leaves_only_hr_manager_and_super_admin_and_moves_old_tickets_to_hr(): void
    {
        $it = TicketCategory::create(['name' => 'IT Support']);
        $manager = TicketCategory::create(['name' => 'Manager']);
        $staff = Staff::create(['employee_code' => 'EMP-9', 'first_name' => 'A', 'last_name' => 'B', 'employment_status' => 'active']);
        $old = Ticket::create(['ticket_number' => 'T-1', 'staff_id' => $staff->id, 'category_id' => $it->id, 'subject' => 'x', 'description' => 'y']);
        $kept = Ticket::create(['ticket_number' => 'T-2', 'staff_id' => $staff->id, 'category_id' => $manager->id, 'subject' => 'x', 'description' => 'y']);

        $this->seed(TicketCategorySeeder::class);
        $this->seed(TicketCategorySeeder::class); // safe to run again

        $this->assertEqualsCanonicalizing(['HR', 'Manager', 'Super Admin'], TicketCategory::pluck('name')->all());
        $this->assertSame('HR', $old->fresh()->category->name);
        $this->assertSame($manager->id, $kept->fresh()->category_id);
    }
}
