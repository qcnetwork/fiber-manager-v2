<?php

namespace Database\Factories;

use App\Models\TicketingCustomer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TicketingCustomer>
 */
class TicketingCustomerFactory extends Factory
{
    protected $model = TicketingCustomer::class;

    public function definition(): array
    {
        return [
            'ticketing_id' => (string) fake()->unique()->numberBetween(202400000, 202699999),
            'name' => fake()->name(),
            'phone' => '628'.fake()->numerify('##########'),
            'address' => fake()->streetAddress(),
            'lat' => -7.05 + fake()->randomFloat(4, -0.01, 0.01),
            'lng' => 109.71 + fake()->randomFloat(4, -0.01, 0.01),
            'network' => null,
            'synced_at' => now(),
        ];
    }
}
