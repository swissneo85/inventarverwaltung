<?php

namespace Database\Factories;

use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Room> */
class RoomFactory extends Factory
{
    protected $model = Room::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Keller', 'Estrich', 'Garage', 'Büro', 'Küche', 'Wohnzimmer', 'Bastelraum', 'Reduit']) . ' ' . fake()->numberBetween(1, 999),
            'description' => null,
            'sort_order' => 0,
            'active' => true,
        ];
    }
}
