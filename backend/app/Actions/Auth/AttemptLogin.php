<?php

namespace App\Actions\Auth;

use App\Actions\ActionException;
use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Prüft Benutzername und Passwort, schreibt das Login-Protokoll und sperrt
 * nach zu vielen Fehlversuchen. Gemeinsam für die App (POST /api/login) und
 * die Login-Seite des MCP-Servers (/oauth/login).
 */
class AttemptLogin
{
    /** Fehlversuche pro IP innerhalb von SPERR_MINUTEN, ab denen gesperrt wird. */
    public const MAX_FEHLVERSUCHE = 10;

    public const SPERR_MINUTEN = 30;

    /**
     * @throws ActionException 429 gesperrt, 401 falsche Angaben, 403 deaktiviert
     */
    public function handle(string $username, string $password, string $ip, ?string $userAgent): User
    {
        $userAgent ??= '';

        if (LoginLog::isSuspicious($ip, self::MAX_FEHLVERSUCHE, self::SPERR_MINUTEN)) {
            throw new ActionException('Zu viele fehlgeschlagene Login-Versuche. Bitte versuchen Sie es später erneut.', 429);
        }

        $user = User::where('username', $username)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            LoginLog::logFailure($username, $ip, $userAgent, 'invalid_credentials');
            throw new ActionException('Ungültige Anmeldedaten', 401);
        }

        if (! $user->active) {
            LoginLog::logFailure($username, $ip, $userAgent, 'account_disabled');
            throw new ActionException('Account ist deaktiviert', 403);
        }

        LoginLog::logSuccess($user, $ip, $userAgent);

        $user->last_login_at = now();
        $user->save();

        return $user;
    }
}
