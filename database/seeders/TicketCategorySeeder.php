<?php

namespace Database\Seeders;

use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Leaves exactly three helpdesk categories: HR, Manager, Super Admin (they
 * decide who handles a ticket, see Ticket::audienceFor). Tickets in any other
 * category are moved to "HR" first, then the other categories are removed.
 *
 *   php artisan db:seed --class=TicketCategorySeeder
 */
class TicketCategorySeeder extends Seeder
{
    public const NAMES = ['HR', 'Manager', 'Super Admin'];

    public function run(): void
    {
        DB::transaction(function () {
            $keep = collect(self::NAMES)->mapWithKeys(fn ($name) => [$name => TicketCategory::firstOrCreate(['name' => $name])->id]);

            $others = TicketCategory::whereNotIn('id', $keep->values())->get();
            if ($others->isEmpty()) {
                return;
            }

            $moved = Ticket::whereIn('category_id', $others->pluck('id'))->update(['category_id' => $keep['HR']]);
            // Deleted one by one so the cached /ticket-categories list is flushed.
            $others->each->delete();

            $this->command?->info("Removed {$others->count()} other categories ({$others->pluck('name')->join(', ')}); moved {$moved} tickets to HR.");
        });
    }
}
