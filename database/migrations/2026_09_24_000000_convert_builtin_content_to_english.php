<?php

use App\Models\Setting;
use App\Support\IndonesianLocationCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->where('key', 'locale')->exists()) {
            Setting::set('locale', 'en');
        }

        $locations = app(IndonesianLocationCatalog::class);

        foreach ($locations->regions as $legacyName => $name) {
            $regionIds = DB::table('regions')->where('country_code', 'ID')->where('name', $legacyName)->pluck('id');

            if ($regionIds->isEmpty()) {
                continue;
            }

            if ($legacyName !== $name) {
                DB::table('regions')->whereIn('id', $regionIds)->update(['name' => $name]);
            }

            foreach ($locations->cities[$name] ?? [] as $legacyCity => $city) {
                DB::table('cities')->whereIn('region_id', $regionIds)->where('name', $legacyCity)->update(['name' => $city]);
            }
        }

        $properties = json_decode(File::get(database_path('data/demo-properties.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach ($properties as $slug => $property) {
            foreach ($property['legacy'] as $field => $original) {
                DB::table('properties')->where('slug', $slug)->where($field, $original)->update([$field => $property[$field]]);
            }
        }
    }

    public function down(): void
    {
        // Keep the English values, which may have been edited since the upgrade.
    }
};
