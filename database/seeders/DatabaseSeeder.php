<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\AccessRoles;
use Illuminate\Database\Seeder;

/**
 * A fresh install: the access roles, the first super admin, and the company
 * settings. Locations, staff and products come from the existing system
 * (php artisan existing-system:sync).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        AccessRoles::ensure();

        $this->call([
            CurrencySeeder::class,
            SettingsSeeder::class,
            SuperUserSeeder::class,
        ]);
    }
}
