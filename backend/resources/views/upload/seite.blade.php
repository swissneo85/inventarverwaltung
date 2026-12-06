@extends('mcp.layout')

@section('title', 'Dateien hochladen')

@section('inhalt')
    <style>
        select, input[type=file] { width: 100%; font-size: 1rem; padding: .55rem; border: 1px solid #d1d5db; border-radius: .5rem; background: #fff; }
        .ok { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; border-radius: .5rem; padding: .6rem .75rem; margin-top: 1rem; }
    </style>

    <h1>Dateien hochladen</h1>
    <p>zu <strong>{{ $link->item->display_id }} {{ $link->item->name }}</strong></p>
    <p class="klein">
        Gültig bis {{ $link->expires_at->timezone('Europe/Zurich')->format('H:i') }} Uhr,
        noch {{ $link->verbleibend() }} {{ $link->verbleibend() === 1 ? 'Datei' : 'Dateien' }}.
    </p>

    @if ($meldung)
        <div class="ok">{{ $meldung }} Du kannst weitere hochladen.</div>
    @endif

    @if ($errors->any())
        <div class="fehler">
            <ul>
                @foreach ($errors->all() as $fehler)
                    <li>{{ $fehler }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="post" action="/u/{{ request()->route('token') }}" enctype="multipart/form-data">
        @csrf
        <label for="art">Was lädst du hoch?</label>
        <select id="art" name="art">
            @foreach ($arten as $wert => $titel)
                <option value="{{ $wert }}" @selected(old('art', 'foto') === $wert)>{{ $titel }}</option>
            @endforeach
        </select>

        <label for="dateien">Foto aufnehmen oder Datei wählen</label>
        <input id="dateien" type="file" name="dateien[]" accept="image/*,application/pdf" multiple required>

        <button type="submit" class="haupt">Hochladen</button>
    </form>
@endsection
