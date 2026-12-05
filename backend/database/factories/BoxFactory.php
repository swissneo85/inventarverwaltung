<?php

namespace Database\Factories;

use App\Models\Box;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Box> */
class BoxFactory extends Factory
{
    protected $model = Box::class;

    public function definition(): array
    {
        return [
            'name' => 'Kiste ' . fake()->unique()->numberBetween(1, 9999),
            'room_id' => Room::factory(),
            'is_in_inbox' => false,
            'box_type' => 'Kiste',
            'sort_order' => 0,
        ];
    }

    public function inInbox(): static
    {
        return $this->state(['room_id' => null, 'is_in_inbox' => true]);
    }
}
