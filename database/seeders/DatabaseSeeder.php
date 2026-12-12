<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([StaffSeeder::class]);

        // Demo members, plans, subscriptions and invoices are permanent
        // financial records once written, so they are only seeded where
        // they belong (WorkspaceSeeder refuses anywhere else, too).
        if (! WorkspaceSeeder::allowedIn(app()->environment())) {
            $this->command?->warn('Demo data (WorkspaceSeeder) skipped: it is only seeded in the '
                .implode(' and ', WorkspaceSeeder::ENVIRONMENTS).' environments.');

            return;
        }

        $this->call([WorkspaceSeeder::class]);
    }
}
