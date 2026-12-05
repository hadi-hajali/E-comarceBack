<?php

namespace Database\Seeders;

use App\Models\StoreSetting;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        StoreSetting::updateOrCreate(['id' => 1], ['settings' => [
            'store' => ['name' => ['en' => 'Your Store', 'ar' => 'متجرك'], 'description' => ['en' => '', 'ar' => '']],
            'branding' => ['primary_color' => '#18392B', 'secondary_color' => '#D7B98E', 'accent_color' => '#C46B4E', 'background_color' => '#F8F6F1', 'arabic_font' => 'Cairo', 'english_font' => 'Inter'],
            'contact' => [], 'navigation' => [], 'pages' => [], 'currency' => 'USD',
        ]]);
    }
}
