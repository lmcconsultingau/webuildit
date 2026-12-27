<?php

namespace Database\Factories;

use App\Models\BookingRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookingRequest>
 */
class BookingRequestFactory extends Factory
{
    public function pendingPayId(): static
    {
        return $this->state(fn (): array => [
            'status' => 'pending', 'payment_method' => 'payid', 'payment_due_at' => now()->addMinutes(30),
            'starts_at' => now()->addDays(3), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
        ]);
    }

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
            'job' => ['services' => ['flatpack'], 'description' => 'A dining table', 'address' => '1 Example Street, Geelong VIC', 'photos' => [], 'productLinks' => [], 'accessNotes' => ''],
            'status' => 'requested',
        ];
    }
}
