<x-mail::message>
# Dokumentide töötlemine vajab tähelepanu

Järgmised tööd on seiskunud või ootavad läbivaatamist. Vaata nende praegust seisu halduses.

@foreach($issues as $issue)
- Töö #{{ $issue['id'] }} · [dokument #{{ $issue['document'] }}]({{ route('pii.show', $issue['document']) }}) · {{ $issue['kind'] }} · {{ $issue['reason'] }}
@endforeach

<x-mail::button :url="$url">
Vaata töötlemise ülevaadet
</x-mail::button>
</x-mail::message>
