<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Currency;
use Illuminate\Database\Seeder;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        Currency::query()->updateOrCreate(['code' => 'UGX'], ['name' => 'Ugandan Shilling', 'locale' => 'en_UG']);
    }
}
