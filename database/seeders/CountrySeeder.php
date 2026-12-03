<?php

namespace Database\Seeders;

use App\Models\Country;
use Illuminate\Database\Seeder;

class CountrySeeder extends Seeder
{
    /**
     * Countries used by institutions and learners. Extend the list as markets open.
     */
    public function run(): void
    {
        $countries = [
            ['AE', 'الإمارات', 'United Arab Emirates'],
            ['SA', 'السعودية', 'Saudi Arabia'],
            ['QA', 'قطر', 'Qatar'],
            ['KW', 'الكويت', 'Kuwait'],
            ['BH', 'البحرين', 'Bahrain'],
            ['OM', 'عُمان', 'Oman'],
            ['EG', 'مصر', 'Egypt'],
            ['JO', 'الأردن', 'Jordan'],
            ['MY', 'ماليزيا', 'Malaysia'],
            ['ID', 'إندونيسيا', 'Indonesia'],
            ['TR', 'تركيا', 'Türkiye'],
            ['PK', 'باكستان', 'Pakistan'],
            ['CA', 'كندا', 'Canada'],
            ['US', 'الولايات المتحدة', 'United States'],
            ['GB', 'المملكة المتحدة', 'United Kingdom'],
            ['DE', 'ألمانيا', 'Germany'],
            ['FR', 'فرنسا', 'France'],
            ['AU', 'أستراليا', 'Australia'],
        ];

        foreach ($countries as [$code, $nameAr, $nameEn]) {
            Country::query()->updateOrCreate(['code' => $code], ['name_ar' => $nameAr, 'name_en' => $nameEn]);
        }
    }
}
