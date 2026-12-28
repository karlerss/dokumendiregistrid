@extends('layout')

@section('title', 'Töötlemise ülevaade')

@section('content')
    @php
        use App\Application\Pipeline\Monitor;
        $states = Monitor::STATES;
        $outcomes = $states + [
            'failed' => 'Ebaõnnestunud', 'partial' => 'Osaliselt rakendatud',
            'needs_ocr' => 'Vajab OCR-i', 'too_large' => 'Liiga mahukas',
            'reverted' => 'Taastatud', 'skipped' => 'Vahele jäetud', 'deferred' => 'Edasi lükatud',
        ];
    @endphp
    <main class="px-4">
        <div class="flex flex-wrap gap-3 items-center mb-4">
            <h1 class="text-3xl font-bold">Töötlemise ülevaade</h1>
            <a class="text-sm underline text-blue-700" href="{{ route('pii.index') }}">Isikuandmed</a>
        </div>
        @if($documentId)
            <div class="flex flex-wrap gap-3 items-center mb-4">
                <a class="underline" href="{{ route('pii.show', $documentId) }}">Dokument #{{ $documentId }}</a>
                <a class="text-sm underline text-blue-700" href="{{ route('pipeline.index') }}">Kõik dokumendid</a>
            </div>
        @endif
        <section class="mb-6 text-sm">
            <h2 class="text-lg font-semibold mb-2">Automaatsed tööd</h2>
            <p class="mb-3 text-gray-600">
                Tähelepanu vajavad seiskunud ja läbivaatamist ootavad tööd. Viimaste hulka kuuluvad ka ammendunud katsetega tööd.
                Töö on seiskunud, kui see on olnud vähemalt {{ Monitor::STALLED_HOURS }} tundi alustamiseks valmis või töös ilma muutusteta.
            </p>
            <nav aria-label="Tööde olek" class="flex flex-wrap gap-2 mb-4">
                @foreach($states as $key => $label)
                    <a href="{{ route('pipeline.index', ['state' => $key, 'document' => $documentId]) }}"
                       @if($key === $state) aria-current="page" @endif
                       class="px-3 py-1 rounded border {{ $state === $key ? 'bg-gray-900 text-white border-gray-900' : 'border-gray-300 hover:bg-gray-100' }}">
                        {{ $label }} <strong>{{ number_format($counts[$key] ?? 0, 0, ',', ' ') }}</strong>
                    </a>
                @endforeach
            </nav>
            @if($tasks->isEmpty())
                <p class="border rounded p-4 text-gray-600">Selles valikus töid pole.</p>
            @else
                <div class="overflow-x-auto border rounded">
                    <table class="w-full text-left">
                        <thead class="bg-gray-50">
                        <tr>
                            @foreach(['Töö', 'Dokument', 'Olek', 'Katseid', 'Viimane muutus', 'Järgmine katse', 'Teavitus'] as $label)
                                <th scope="col" class="p-3">{{ $label }}</th>
                            @endforeach
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($tasks as $task)
                            <tr class="border-t">
                                <td class="p-3">
                                    #{{ $task->id }} · {{ Monitor::KINDS[$task->kind] ?? 'Muu töö' }}
                                    @if($task->file_id !== null)<div class="text-gray-500">Fail #{{ $task->file_id }}</div>@endif
                                    @if($task->redaction_id)<div class="text-gray-500">Redigeerimine #{{ $task->redaction_id }}</div>@endif
                                </td>
                                <td class="p-3">
                                    <a class="underline text-blue-700" href="{{ route('pii.show', $task->document_id) }}">#{{ $task->document_id }}</a>
                                    @if($task->revision_id)<div class="text-gray-500">Versioon #{{ $task->revision_id }}</div>@endif
                                </td>
                                <td class="p-3">
                                    {{ $states[$task->status] ?? 'Muu' }}
                                    @if(in_array($state, ['attention', 'stalled'], true) && $task->status !== 'review')
                                        <div class="text-red-700">Seiskunud</div>
                                    @endif
                                </td>
                                <td class="p-3">{{ $task->attempts }}</td>
                                <td class="p-3">{{ $task->updated_at?->format('d.m.Y H:i') ?? '—' }}</td>
                                <td class="p-3">{{ in_array($task->status, ['pending', 'retry'], true) ? $task->available_at->format('d.m.Y H:i') : '—' }}</td>
                                <td class="p-3">{{ $task->notified_at?->format('d.m.Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="flex flex-wrap items-center gap-3 mt-2 text-gray-600">
                    <span>Ajavöönd {{ config('app.timezone') }}</span>
                    @if($tasks->previousPageUrl())<a class="underline" href="{{ $tasks->previousPageUrl() }}">Eelmine leht</a>@endif
                    @if($tasks->nextPageUrl())<a class="underline" href="{{ $tasks->nextPageUrl() }}">Järgmine leht</a>@endif
                </div>
            @endif
        </section>
        @if($history)
            <section class="mb-6">
                <h2 class="text-lg font-semibold">Töötlemise ajalugu</h2>
                <p class="text-sm text-gray-600 mb-3">Iga liigi kuni {{ number_format(Monitor::HISTORY_LIMIT, 0, ',', ' ') }} viimast kirjet. Ühel dokumendil võib olla mitu kirjet.</p>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                    @foreach($history as $title => $totals)
                        <div class="border rounded p-4">
                            <h3 class="font-semibold mb-2">{{ $title }}</h3>
                            <dl>
                                @forelse($totals as $key => $count)
                                    <div class="flex justify-between gap-4">
                                        <dt>{{ $outcomes[$key] ?? 'Muu' }}</dt>
                                        <dd class="font-semibold">{{ number_format($count, 0, ',', ' ') }}</dd>
                                    </div>
                                @empty
                                    <div class="text-gray-500">Kirjeid pole.</div>
                                @endforelse
                            </dl>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </main>
@endsection
