<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Status;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/** The first super admin, to sign in and set up the team. Change the password after the first sign-in. */
class SuperUserSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->firstOrCreate(['email' => 'admin@sparkle.test'], [
            'name' => 'Head Office Admin',
            'password' => Hash::make('password'),
            'status' => Status::ACTIVE,
            'is_all_warehouses' => true,
        ]);

        $user->assignRole('admin');
    }
}
