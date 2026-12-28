<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

final class IndonesianLocationCatalog
{
    /** @var array<string, string> */
    public readonly array $regions;

    /** @var array<string, array<string, string>> */
    public readonly array $cities;

    public function __construct()
    {
        $provinces = json_decode(File::get(database_path('data/provinces.json')), true, 512, JSON_THROW_ON_ERROR);
        $regencies = json_decode(File::get(database_path('data/regencies.json')), true, 512, JSON_THROW_ON_ERROR);

        $regions = [];
        $regionsById = [];
        $cities = [];

        foreach ($provinces as $province) {
            $name = $province['province'];
            $regions[$province['legacy_name'] ?? $name] = $name;
            $regionsById[$province['id']] = $name;
        }

        foreach ($regencies as $regency) {
            $region = $regionsById[$regency['province_id']];
            $name = $regency['regency'].' '.$regency['type'];
            $legacyPrefix = $regency['type'] === 'City' ? 'Kota' : 'Kabupaten';
            $legacyName = $regency['legacy_name'] ?? $legacyPrefix.' '.$regency['regency'];
            $cities[$region][$legacyName] = $name;
        }

        $this->regions = $regions;
        $this->cities = $cities;
    }

    public function englishRegion(string $name): string
    {
        return array_change_key_case($this->regions)[strtolower($name)] ?? $name;
    }

    public function englishCity(string $region, string $name): string
    {
        return array_change_key_case($this->cities[$region] ?? [])[strtolower($name)] ?? $name;
    }
}
