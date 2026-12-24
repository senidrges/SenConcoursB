<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Ministere;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ministere>
 */
class MinistereFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Ministère '.fake()->words(2, true),
        ];
    }
}
