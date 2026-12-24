<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\CandidateInscription;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('+221 77 ### ## ##'),
            'role' => UserRole::Candidat,
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function superAdmin(): static
    {
        return $this->state(fn (array $attributes) => ['role' => UserRole::SuperAdmin, 'company_id' => null]);
    }

    /**
     * Administrateur (super admin entreprise) de l'entreprise donnée.
     */
    public function managerOf(Company $company): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => UserRole::SuperAdminEntreprise,
            'company_id' => $company->id,
        ]);
    }

    /**
     * Candidat inscrit dans l'entreprise donnée.
     */
    public function inscribedIn(Company $company): static
    {
        return $this->afterCreating(fn (User $user) => CandidateInscription::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
        ]));
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
