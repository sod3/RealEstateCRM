<?php

namespace Database\Seeders;

use App\Enums\UnitStatus;
use App\Models\City;
use App\Models\Property;
use App\Models\Region;
use App\Models\Unit;
use App\Models\UnitRate;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class PropertyAndUnitSeeder extends Seeder
{
    private const NAMESPACE = 'ope-184-demo';

    private array $unitTemplates = [
        [
            'prefix' => 'A',
            'count' => 4,
            'floor' => 1,
            'capacity' => 1,
            'rates' => [
                ['billing_interval' => 1, 'billing_unit' => 'month', 'amount' => '1500000', 'currency' => 'IDR'],
                ['billing_interval' => 1, 'billing_unit' => 'year', 'amount' => '15000000', 'currency' => 'IDR'],
                ['billing_interval' => 1, 'billing_unit' => 'month', 'amount' => '450.00', 'currency' => 'USD'],
            ],
        ],
        [
            'prefix' => 'B',
            'count' => 4,
            'floor' => 2,
            'capacity' => 3,
            'rates' => [
                ['billing_interval' => 1, 'billing_unit' => 'month', 'amount' => '1800000', 'currency' => 'IDR'],
                ['billing_interval' => 3, 'billing_unit' => 'month', 'amount' => '5000000', 'currency' => 'IDR'],
            ],
        ],
        [
            'prefix' => 'C',
            'count' => 4,
            'floor' => 3,
            'capacity' => 1,
            'rates' => [
                ['billing_interval' => 1, 'billing_unit' => 'month', 'amount' => '2200000', 'currency' => 'IDR'],
                ['billing_interval' => 1, 'billing_unit' => 'week', 'amount' => '600000', 'currency' => 'IDR'],
            ],
        ],
    ];

    public function run(): void
    {
        $now = now();
        $properties = json_decode(File::get(database_path('data/demo-properties.json')), true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($now, $properties): void {
            foreach ($properties as $slug => $data) {
                $region = Region::query()
                    ->where('country_code', 'ID')
                    ->where('name', $data['region_name'])
                    ->firstOrFail();
                $city = City::query()
                    ->where('region_id', $region->id)
                    ->where('name', $data['city_name'])
                    ->firstOrFail();

                $property = $this->upsertProperty($slug, $data, $region->id, $city->id);

                foreach ($this->unitTemplates as $template) {
                    for ($index = 1; $index <= $template['count']; $index++) {
                        $unit = $this->upsertUnit($property, $template, $index);

                        foreach ($template['rates'] as $rate) {
                            $this->upsertRate($unit, $rate, $now);
                        }
                    }
                }
            }
        });
    }

    /**
     * @param  array{name: string, address: string, region_name: string, city_name: string, postal_code: string, phone: string, description: string}  $data
     */
    private function upsertProperty(string $slug, array $data, int $regionId, int $cityId): Property
    {
        $property = Property::withTrashed()->firstOrNew(['slug' => $slug]);

        if ($property->trashed()) {
            $property->restoreQuietly();
        }

        $property->forceFill([
            'name' => $data['name'],
            'type' => 'boarding_house',
            'slug' => $slug,
            'address' => $data['address'],
            'region_id' => $regionId,
            'city_id' => $cityId,
            'postal_code' => $data['postal_code'],
            'phone' => $data['phone'],
            'description' => $data['description'],
            'is_active' => true,
        ])->saveQuietly();

        return $property->refresh();
    }

    /**
     * @param  array{prefix: string, count: int, floor: int, capacity: int, rates: array<int, array{billing_interval: int, billing_unit: string, amount: string, currency: string}>}  $template
     */
    private function upsertUnit(Property $property, array $template, int $index): Unit
    {
        $name = $template['prefix'].$index;
        $unit = Unit::withTrashed()->firstOrNew([
            'property_id' => $property->id,
            'name' => $name,
        ]);

        if ($unit->trashed()) {
            $unit->restoreQuietly();
        }

        $status = $unit->leases()->active()->exists()
            ? UnitStatus::Occupied
            : UnitStatus::Available;

        $unit->forceFill([
            'property_id' => $property->id,
            'name' => $name,
            'slug' => self::NAMESPACE.'-'.str($property->slug.'-'.$name)->slug(),
            'floor' => (string) $template['floor'],
            'size_sqm' => 16 + ($index * 2),
            'capacity' => $template['capacity'],
            'status' => $status,
            'notes' => 'OpenKOS demonstration unit.',
        ])->saveQuietly();

        return $unit->refresh();
    }

    /**
     * @param  array{billing_interval: int, billing_unit: string, amount: string, currency: string}  $rateData
     */
    private function upsertRate(Unit $unit, array $rateData, CarbonInterface $now): UnitRate
    {
        $rate = UnitRate::query()->firstOrNew([
            'unit_id' => $unit->id,
            'billing_interval' => $rateData['billing_interval'],
            'billing_unit' => $rateData['billing_unit'],
            'currency' => $rateData['currency'],
        ]);

        $rate->forceFill([
            'unit_id' => $unit->id,
            'billing_interval' => $rateData['billing_interval'],
            'billing_unit' => $rateData['billing_unit'],
            'amount' => $rateData['amount'],
            'currency' => $rateData['currency'],
            'is_active' => true,
            'effective_from' => $now->copy()->startOfMonth()->toDateString(),
            'effective_until' => null,
        ])->saveQuietly();

        return $rate->refresh();
    }
}
