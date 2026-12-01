<?php

namespace Database\Factories;

use App\Models\PsgcLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PsgcLocation>
 */
class PsgcLocationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('#########'),
            'psgc_10_digit_code' => null,
            'name' => fake()->unique()->city(),
            'level' => PsgcLocation::LevelProvince,
            'region_code' => '040000000',
            'province_code' => null,
            'city_municipality_code' => null,
        ];
    }

    public function province(): static
    {
        return $this->state(fn (): array => ['level' => PsgcLocation::LevelProvince]);
    }

    public function city(PsgcLocation $province): static
    {
        return $this->state(fn (): array => [
            'level' => PsgcLocation::LevelCity,
            'region_code' => $province->region_code,
            'province_code' => $province->code,
        ]);
    }

    public function barangay(PsgcLocation $cityMunicipality): static
    {
        return $this->state(fn (): array => [
            'level' => PsgcLocation::LevelBarangay,
            'name' => 'Barangay '.fake()->unique()->numberBetween(1, 99999),
            'region_code' => $cityMunicipality->region_code,
            'province_code' => $cityMunicipality->province_code,
            'city_municipality_code' => $cityMunicipality->code,
        ]);
    }
}
