<?php

namespace Database\Factories;

use App\Models\FacultyAvailabilityChangeRequest;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FacultyAvailabilityChangeRequest>
 */
class FacultyAvailabilityChangeRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'term_id' => Term::factory(),
            'faculty_user_id' => User::factory(),
            'message' => fake()->sentence(),
            'requested_at' => now(),
        ];
    }

    public function closed(string $outcome = FacultyAvailabilityChangeRequest::OutcomeDeclined): static
    {
        return $this->state(fn (): array => [
            'closed_at' => now(),
            'outcome' => $outcome,
            'reply' => fake()->sentence(),
        ]);
    }
}
