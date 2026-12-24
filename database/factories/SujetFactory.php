<?php

namespace Database\Factories;

use App\Enums\SujetType;
use App\Models\Matiere;
use App\Models\Sujet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sujet>
 */
class SujetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'matiere_id' => Matiere::factory(),
            'company_id' => fn (array $attributes) => Matiere::find($attributes['matiere_id'])->company_id,
            'title' => 'Sujet '.fake()->words(3, true),
            'type' => SujetType::Simple,
            'content' => fake()->paragraph(),
            'montant' => 0,
        ];
    }
}
