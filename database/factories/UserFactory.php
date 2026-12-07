<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'github_id' => fake()->unique()->numberBetween(1000, 9_999_999),
            'github_login' => 'user-'.fake()->unique()->numberBetween(1, 9_999_999),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }

    public function onboarded(): static
    {
        return $this->afterMaking(fn (User $user) => $user->forceFill(['areas' => ['web'], 'consented_at' => now()]));
    }

    public function admin(): static
    {
        return $this->onboarded()->afterMaking(fn (User $user) => $user->forceFill(['role' => 'admin']));
    }
}
