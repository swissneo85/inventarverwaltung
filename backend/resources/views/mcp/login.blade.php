@extends('mcp.layout')

@section('title', 'Anmelden')

@section('inhalt')
    @if ($user)
        <h1>Angemeldet</h1>
        <p>Du bist als <strong>{{ $user->name }}</strong> angemeldet.</p>
        <p class="klein">Diese Seite gehört zum Claude-Konnektor der Inventarverwaltung. Die Freigabe startest du in claude.ai.</p>
        <form method="POST" action="{{ route('mcp.logout') }}">
            @csrf
            <button type="submit" class="neben">Abmelden</button>
        </form>
    @else
        <h1>Inventar: Anmelden</h1>
        <p class="klein">Melde dich mit deinem Benutzer der Inventarverwaltung an, um Claude den Zugriff zu erlauben.</p>

        @if ($errors->any())
            <div class="fehler" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('mcp.login') }}">
            @csrf
            <label for="username">Benutzername</label>
            <input id="username" name="username" type="text" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" required autofocus>

            <label for="password">Passwort</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>

            <button type="submit" class="haupt">Anmelden</button>
        </form>
    @endif
@endsection
