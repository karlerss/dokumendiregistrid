@extends('layout')
@section('title', 'Avalik juurdepääs')
@section('content')
<main class="max-w-xl mx-auto px-5 py-10">
    <h1 class="text-3xl font-bold mb-6">Avalik juurdepääs</h1>
    @if(session('saved'))<p role="status" class="mb-4">Seadistus on salvestatud.</p>@endif
    <p class="mb-3">Portaal ja failid on <strong>{{ $open ? 'avalikud' : 'suletud' }}</strong>.</p>
    <p class="mb-6">Muudatus kehtib kõigile külastajatele ning hõlmab otsingut, dokumente, API-t ja failide otselinke. Sisselogitud haldurina saad ka suletud portaalis dokumente ja faile vaadata. Teistele jäävad failide otselingid suletuks.</p>
    <form method="post" action="{{ route('portal.update') }}">
        @csrf
        <input type="hidden" name="state" value="{{ $open ? 'closed' : 'open' }}">
        @unless($open)
            <label for="confirmation" class="block mb-2">Portaali ja kõigi avalike failide taasavamiseks kirjuta <strong>AVA</strong>.</label>
            <input id="confirmation" name="confirmation" required pattern="AVA" autocomplete="off" class="border rounded p-2 mb-4">
            @error('confirmation')<p role="alert">Kinnituseks on vaja sisestada AVA.</p>@enderror
        @endunless
        <button class="block rounded bg-red-800 text-white px-5 py-3 font-semibold" type="submit">{{ $open ? 'Sulge portaal ja failid avalikkusele' : 'Ava portaal ja failid avalikkusele' }}</button>
    </form>
</main>
@endsection
