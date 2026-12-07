<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ProjectFactory extends Factory
{
    public function definition(): array
    {
        $slug = 'project-'.fake()->unique()->numberBetween(1, 9_999_999);

        return [
            'github_repo_id' => fake()->unique()->numberBetween(1000, 9_999_999),
            'full_name' => "contribo-id/{$slug}",
            'slug' => $slug,
            'title' => fake()->words(3, true),
            'summary' => fake()->sentence(),
            'category' => 'web',
            'difficulty' => 'beginner',
            'is_active' => true,
        ];
    }
}
