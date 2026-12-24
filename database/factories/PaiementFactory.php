<?php

namespace Database\Factories;

use App\Enums\PaymentNetwork;
use App\Enums\PaymentTargetType;
use App\Enums\SessionStatus;
use App\Models\Concours;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Paiement>
 */
class PaiementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'company_id' => fn (array $attributes) => Concours::find($attributes['target_id'])?->company_id,
            'target_type' => PaymentTargetType::Concours,
            'target_id' => Concours::factory(),
            'network' => PaymentNetwork::Wave->value,
            'phone_number' => fake()->numerify('77#######'),
            'montant_requis' => 5000,
            'session_status' => SessionStatus::AwaitingProof,
            'expires_at' => now()->addHour(),
        ];
    }

    /**
     * Paiement validé pour une cible donnée.
     */
    public function validatedFor(PaymentTargetType $type, string $targetId, string $companyId): static
    {
        return $this->state(fn (array $attributes) => [
            'target_type' => $type,
            'target_id' => $targetId,
            'company_id' => $companyId,
            'montant_paye' => $attributes['montant_requis'],
            'numero_transaction' => fake()->unique()->bothify('TX########'),
            'session_status' => SessionStatus::Validated,
            'validated_at' => now(),
        ]);
    }
}
