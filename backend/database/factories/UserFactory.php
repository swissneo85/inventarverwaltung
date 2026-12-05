<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'geheim123',
            'role' => User::ROLE_EDITOR,
            'active' => true,
            'kaufpreis_sichtbar' => false,
        ];
    }

    public function admin(): static
    {
        return $this->state(['role' => User::ROLE_ADMIN, 'kaufpreis_sichtbar' => true]);
    }

    public function viewer(): static
    {
        return $this->state(['role' => User::ROLE_VIEWER]);
    }
}
