<?php

namespace Database\Factories;

use App\Models\QuoteRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuoteRequest>
 */
class QuoteRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => fake()->uuid(),
            'details' => ['firstName' => fake()->firstName(), 'lastName' => fake()->lastName(), 'email' => fake()->safeEmail(), 'mobile' => '+61491570006'],
            'job' => ['services' => ['flatpack'], 'description' => 'A dining table', 'address' => '1 Example Street, Geelong VIC', 'photos' => [], 'productLinks' => [], 'metres' => null],
        ];
    }
}
