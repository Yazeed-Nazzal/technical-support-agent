<?php

namespace Database\Factories;

use App\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Course> */
class CourseFactory extends Factory
{
    /**
     * Provide a development fixture with valid related records.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['title' => fake()->unique()->sentence(3), 'description' => fake()->paragraph(), 'price' => fake()->randomElement(['49.00', '79.00', '99.00']), 'is_active' => true];
    }
}
