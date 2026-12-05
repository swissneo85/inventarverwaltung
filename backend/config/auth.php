<?php

/*
 * Anmeldung
 *
 * - web:     Session (nur Login- und Freigabeseite auf dem MCP-Host)
 * - sanctum: Bearer-Token der Vue-App (eigener Guard aus laravel/sanctum)
 * - api:     OAuth-Token von Passport, nur für /mcp
 *
 * Für api gibt es ein eigenes Benutzermodell (McpUser), weil Sanctum und
 * Passport nicht im selben Modell zusammen gehen. Beide lesen die Tabelle users.
 */

return [

    'defaults' => [
        'guard' => 'web',
        'passwords' => 'users',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'passport',
            'provider' => 'mcp_users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\User::class,
        ],

        'mcp_users' => [
            'driver' => 'eloquent',
            'model' => App\Models\McpUser::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => 10800,

];
