<?php

namespace Database\Factories;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Standard: Gegenstand in der Inbox. Mit inRoom(), inBox(), accessoryOf() an einen Ort legen.
 *
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Bohrmaschine', 'Akkuschrauber', 'Zelt', 'Schlafsack', 'Laptop', 'Kabelrolle', 'Leiter', 'Fondue-Set']) . ' ' . fake()->numberBetween(1, 9999),
            'status' => 'aktiv',
            'quantity' => 1,
            'currency' => 'CHF',
            'room_id' => null,
            'box_id' => null,
            'parent_item_id' => null,
            'is_in_inbox' => true,
        ];
    }

    public function inRoom(?Room $room = null): static
    {
        return $this->state(fn () => [
            'room_id' => $room?->id ?? Room::factory(),
            'box_id' => null,
            'parent_item_id' => null,
            'is_in_inbox' => false,
        ]);
    }

    public function inBox(?Box $box = null): static
    {
        return $this->state(fn () => [
            'room_id' => null,
            'box_id' => $box?->id ?? Box::factory(),
            'parent_item_id' => null,
            'is_in_inbox' => false,
        ]);
    }

    public function accessoryOf(Item $parent): static
    {
        return $this->state([
            'room_id' => null,
            'box_id' => null,
            'parent_item_id' => $parent->id,
            'is_in_inbox' => false,
        ]);
    }

    public function withStatus(string $status): static
    {
        return $this->state(['status' => $status]);
    }
}
