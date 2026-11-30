<?php

namespace Database\Factories;

use App\Models\InstallRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InstallRequest>
 */
class InstallRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'submitted_by_name' => fake()->name(),
            'qcnet_id' => fake()->unique()->numberBetween(1, 4_000_000_000),
            'name' => fake()->name(),
            'phone_wa' => '08'.fake()->numerify('##########'),
            'address' => fake()->address(),
            'package_name' => 'Paket 20 Mbps',
            'note' => null,
            'lat' => fake()->latitude(-6.25, -6.15),
            'lng' => fake()->longitude(106.75, 106.85),
            'status' => 'Pending',
        ];
    }
}
