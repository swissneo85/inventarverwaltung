<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Passport-Routen registrieren wir selbst, gebunden an den MCP-Host (routes/mcp.php).
        Passport::ignoreRoutes();

        // Nur Authorization Code mit PKCE und Refresh-Token werden gebraucht.
        Passport::$deviceCodeGrantEnabled = false;

        // Bildabruf aus dem Internet (MCP foto-von-url-hinzufuegen); Tests simulieren ihn mit Http::fake().
        $this->app->bind(\App\Support\Bildabruf\Uebertragung::class, \App\Support\Bildabruf\HttpUebertragung::class);
    }

    public function boot(): void
    {
        // Eigene, schlichte Freigabeseite (resources/views/mcp/authorize.blade.php)
        Passport::authorizationView('mcp.authorize');

        // Kurzlebige Zugriffstokens; claude.ai holt mit dem Refresh-Token neue.
        // Läuft der Refresh-Token ab, muss der Konnektor in claude.ai neu verbunden werden.
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(90));

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(config('mcp.rate_limit', 120))
            ->by('mcp:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Seite /u/{token}: wer Tokens durchprobiert, ist schnell gebremst.
        RateLimiter::for('upload-link', fn (Request $request) => Limit::perMinute(30)->by('upload-link:'.$request->ip()));
    }
}
