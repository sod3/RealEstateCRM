<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Region;
use App\Support\IndonesianLocationCatalog;
use Illuminate\Database\Seeder;

class RegionAndCitySeeder extends Seeder
{
    public function run(IndonesianLocationCatalog $locations): void
    {
        foreach ($locations->regions as $name) {
            $region = Region::firstOrCreate([
                'country_code' => 'ID',
                'name' => $name,
            ]);

            foreach ($locations->cities[$name] ?? [] as $city) {
                City::firstOrCreate([
                    'region_id' => $region->id,
                    'name' => $city,
                ]);
            }
        }
    }
}
