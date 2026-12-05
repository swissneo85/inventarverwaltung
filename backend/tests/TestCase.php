<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Meldet einen Benutzer mit der Rolle an (admin, editor, viewer) und gibt ihn zurück. */
    protected function actingAsRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(['role' => $role] + $attributes);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }
}
