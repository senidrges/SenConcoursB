<?php

namespace Database\Factories;

use App\Enums\PricingMode;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Ministere;
use App\Models\TypeConcours;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Concours>
 */
class ConcoursFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'type_concours_id' => fn (array $attributes) => TypeConcours::factory()->create(['company_id' => $attributes['company_id']])->id,
            'ministere_id' => fn (array $attributes) => Ministere::factory()->create(['company_id' => $attributes['company_id']])->id,
            'name' => 'Concours '.fake()->words(3, true),
            'pricing_mode' => PricingMode::Gratuit,
            'montant' => 0,
        ];
    }

    public function pricedAt(PricingMode $mode, int $montant = 0): static
    {
        return $this->state(fn (array $attributes) => ['pricing_mode' => $mode, 'montant' => $montant]);
    }
}
