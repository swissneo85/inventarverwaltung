<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Category> */
class CategoryFactory extends Factory
{
    protected $model = Category::class;

    public function definition(): array
    {
        return [
            'name' => 'Kategorie ' . fake()->unique()->numberBetween(1, 9999),
            'parent_id' => null,
            'active' => true,
        ];
    }
}
