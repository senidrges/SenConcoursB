<?php

namespace Database\Factories;

use App\Models\Announcement;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'author_id' => fn (array $attributes) => User::factory()->managerOf(Company::find($attributes['company_id'])),
            'title' => fake()->sentence(4),
            'content' => fake()->paragraph(),
        ];
    }
}
