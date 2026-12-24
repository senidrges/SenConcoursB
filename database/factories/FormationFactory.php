<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Formation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Formation>
 */
class FormationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Pack '.fake()->unique()->words(2, true),
            'montant' => 15000,
        ];
    }
}
