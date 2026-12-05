<?php

namespace Database\Factories;

use App\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Person hat (noch) kein HasFactory, deshalb über PersonFactory::new() verwenden.
 *
 * @extends Factory<Person>
 */
class PersonFactory extends Factory
{
    protected $model = Person::class;

    public function definition(): array
    {
        return [
            'name' => fake()->firstName(),
            'is_active' => true,
        ];
    }
}
