@extends('mcp.layout')

@section('title', 'Link abgelaufen')

@section('inhalt')
    <h1>Link abgelaufen</h1>
    <p>{{ $grund }}</p>
    <p class="klein">Bitte Claude um einen neuen Link.</p>
@endsection
