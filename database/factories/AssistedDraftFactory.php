<?php

namespace Database\Factories;

use App\Models\AssistedDraft;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AssistedDraft> */
class AssistedDraftFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'administrator_id' => User::factory(),
            'booking' => false,
            'payload' => [
                'step' => 'details',
                'details' => [
                    'firstName' => fake()->firstName(), 'lastName' => fake()->lastName(),
                    'email' => fake()->safeEmail(), 'mobile' => '+61491570006',
                ],
                'addresses' => [],
                'address' => '',
            ],
        ];
    }
}
