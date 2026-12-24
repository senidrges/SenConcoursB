<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            'email' => fake()->unique()->companyEmail(),
            'responsible_name' => fake()->name(),
            'responsible_phone' => fake()->numerify('+221 77 ### ## ##'),
            'policy_accepted' => true,
            'is_active' => true,
        ];
    }
}
