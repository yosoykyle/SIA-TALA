<?php

namespace Database\Factories;

use App\Models\CampusPhoto;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CampusPhoto>
 */
class CampusPhotoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'path' => CampusPhoto::Directory.Str::random(40).'.webp',
            'description' => fake()->sentence(4),
            'sort_order' => fake()->unique()->numberBetween(1, 100000),
            'is_visible' => true,
        ];
    }

    public function hidden(): static
    {
        return $this->state(['is_visible' => false]);
    }
}
