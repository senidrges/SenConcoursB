<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\TypeConcours;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TypeConcours>
 */
class TypeConcoursFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->randomElement(['Concours direct', 'Concours professionnel', 'Examen']),
        ];
    }
}
