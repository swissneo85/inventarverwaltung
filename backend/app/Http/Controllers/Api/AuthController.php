<?php

namespace App\Http\Controllers\Api;

use App\Actions\Auth\AttemptLogin;
use Illuminate\Http\Request;

class AuthController extends BaseApiController
{
    /**
     * Login
     */
    public function login(Request $request, AttemptLogin $attemptLogin)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        // Sperre, Login-Protokoll und last_login_at; Fehler kommen als ActionException
        // im gewohnten Format zurück (429, 401, 403).
        $user = $attemptLogin->handle(
            $request->username,
            $request->password,
            $request->ip(),
            $request->userAgent(),
        );

        $token = $user->createToken('auth-token')->plainTextToken;

        $user->load('categoryPermissions');

        return $this->success([
            'user' => $user,
            'token' => $token,
            'roles' => [$user->role],
            'category_permissions' => $user->role === 'viewer'
                ? $user->categoryPermissions->pluck('id')
                : null,
        ], 'Login erfolgreich');
    }

    /**
     * Logout
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return $this->success(null, 'Logout erfolgreich');
    }

    /**
     * Aktuelle Benutzer-Info
     */
    public function me(Request $request)
    {
        return $this->success($request->user());
    }

    /**
     * Token erneuern
     */
    public function refresh(Request $request)
    {
        $user = $request->user();
        $oldToken = $user->currentAccessToken();
        $newToken = $user->createToken('auth-token')->plainTextToken;
        $oldToken->delete();
        
        return $this->success([
            'token' => $newToken,
        ], 'Token erneuert');
    }
}