<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

class IssueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'github_issue_id' => fake()->unique()->numberBetween(1000, 9_999_999),
            'number' => fake()->unique()->numberBetween(1, 99_999),
            'title' => fake()->sentence(),
            'state' => 'open',
            'github_updated_at' => now(),
        ];
    }
}
