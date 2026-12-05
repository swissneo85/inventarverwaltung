@extends('mcp.layout')

@section('title', 'Zugriff erlauben')

@section('inhalt')
    <h1>Zugriff erlauben?</h1>
    <p><strong>{{ $client->name }}</strong> möchte in deinem Namen auf das Inventar zugreifen.</p>
    <p class="klein">
        Angemeldet als <strong>{{ $user->name }}</strong> (Rolle: {{ $user->role }}).
        Claude darf damit genau das, was du in der Inventarverwaltung darfst.
    </p>

    @php($redirectUri = $request->query('redirect_uri'))
    @if ($redirectUri)
        <p class="klein">Danach geht es weiter zu: {{ $redirectUri }}</p>
    @endif

    <div class="knoepfe">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="neben">Ablehnen</button>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="state" value="">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="haupt">Erlauben</button>
        </form>
    </div>

    <form method="POST" action="{{ route('mcp.logout') }}" style="margin-top: 1rem; text-align: center;">
        @csrf
        <button type="submit" class="link">Nicht {{ $user->name }}? Abmelden</button>
    </form>
@endsection
