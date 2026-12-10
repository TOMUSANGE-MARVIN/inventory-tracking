<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        Setting::query()->updateOrCreate(['id' => 1], [
            'company_name' => 'Sparkle Salons',
            'company_email' => 'info@sparkle.test',
            'company_phone' => '',
            'company_address' => 'Kampala, Uganda',
            'company_tax' => '0',
            'default_currency_id' => Currency::query()->where('code', 'UGX')->value('id'),
            'default_currency_position' => 'left',
            'default_date_format' => 'd-m-Y',
            'default_language' => 'en',
            'is_rtl' => false,
        ]);
    }
}
