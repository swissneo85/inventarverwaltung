<?php

namespace App\Http\Controllers\Mcp;

use App\Actions\ActionException;
use App\Actions\Auth\AttemptLogin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Login-Seite auf dem MCP-Host. Nur nötig, damit Passport bei der Freigabe
 * für claude.ai weiss, wer im Browser sitzt. Gleiche Prüfung wie in der App
 * (Login-Protokoll, Sperre nach Fehlversuchen, deaktivierte Konten).
 */
class LoginController extends Controller
{
    public function show(): View
    {
        return view('mcp.login', ['user' => Auth::guard('web')->user()]);
    }

    public function login(Request $request, AttemptLogin $attemptLogin): RedirectResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:255',
            'password' => 'required|string|max:255',
        ]);

        try {
            $user = $attemptLogin->handle($data['username'], $data['password'], $request->ip(), $request->userAgent());
        } catch (ActionException $e) {
            return back()->withInput($request->only('username'))->withErrors(['username' => $e->getMessage()]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // Ohne gemerkte Adresse (Seite direkt aufgerufen) gibt es nichts weiter zu tun.
        return redirect()->intended(route('mcp.login'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('mcp.login');
    }
}
