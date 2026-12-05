<?php

namespace Tests\Feature\Mcp;

use App\Models\McpUser;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Passport\Passport;
use Tests\TestCase;

abstract class McpTestCase extends TestCase
{
    /** MCP_URL aus phpunit.xml */
    protected const MCP = 'http://inventar-mcp.test';

    /** Passport-Schlüssel, einmal pro Testlauf in einem Temp-Ordner erzeugt */
    private static ?string $keyDir = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$keyDir === null) {
            self::$keyDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'inventar-passport-'.getmypid();
            @mkdir(self::$keyDir);
            Passport::loadKeysFrom(self::$keyDir);
            Artisan::call('passport:keys', ['--force' => true]);
            register_shutdown_function(function () {
                array_map('unlink', glob(self::$keyDir.DIRECTORY_SEPARATOR.'*') ?: []);
                @rmdir(self::$keyDir);
            });
        }

        Passport::loadKeysFrom(self::$keyDir);
    }

    /** Benutzer mit Rolle, als McpUser (so liefert ihn der Guard «api»). */
    protected function mcpUser(string $role = 'editor', array $attributes = []): McpUser
    {
        $user = User::factory()->create(['role' => $role] + $attributes);

        return McpUser::findOrFail($user->id);
    }
}
