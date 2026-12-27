<section id="originaalid" class="mb-6 rounded border border-gray-300 p-4">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 class="text-lg font-bold">Originaalfailid</h2>
        <span class="text-xs text-gray-600">Avaldamata versioon · ainult ülevaatajatele</span>
    </div>
    @foreach($originals as $file)
        @php
            $url = route('document.original', [$document, $file['revision_id'], $file['id']]);
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $preview = in_array($ext, ['pdf', 'txt'], true);
        @endphp
        <div class="border-t border-gray-200 py-3" data-original>
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="min-w-0 break-all font-medium">{{ $file['name'] }}</span>
                <span class="text-xs text-gray-600">{{ number_format(ceil($file['size'] / 1024), 0, ',', ' ') }} kB</span>
            </div>
            <div class="flex flex-wrap gap-4 text-sm mt-2">
                @if($preview)
                    <a class="text-blue-700 underline" data-open-original href="{{ $url }}"
                       target="_blank" rel="noopener noreferrer">Ava uuel vahelehel</a>
                @endif
                <a class="text-blue-700 underline" href="{{ $url }}?download=1" download>Laadi alla</a>
            </div>
            @if($preview)
                <details class="mt-3" @if($loop->first) open @endif>
                    <summary class="cursor-pointer text-sm font-medium">Eelvaade</summary>
                    <p class="mt-2 text-sm text-gray-600" role="status">Laadin eelvaadet…</p>
                    <div class="mt-2" data-pages hidden>
                        <div class="flex items-center justify-between gap-2 rounded bg-gray-100 p-2 text-sm">
                            <button type="button" class="px-2 py-1 text-blue-700 disabled:text-gray-400" data-prev>Eelmine</button>
                            <span aria-live="polite"></span>
                            <button type="button" class="px-2 py-1 text-blue-700 disabled:text-gray-400" data-next>Järgmine</button>
                        </div>
                    </div>
                    <canvas class="mt-2 w-full border border-gray-200" aria-label="PDF-i eelvaade" hidden></canvas>
                    <pre class="mt-2 max-h-[75vh] overflow-auto whitespace-pre-wrap break-words bg-gray-50 p-3 text-sm" hidden></pre>
                </details>
            @endif
        </div>
    @endforeach
</section>
@vite('resources/js/review-originals.js')
