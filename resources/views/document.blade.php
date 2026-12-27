@extends('layout')

@section('title', "$document->title - {$document->organisation->name}")

@section('description', $document->ai_summary ? strip_tags($document->ai_summary) : '')

@section('head')
    <link rel="canonical"
          href="{{route('document', ['document' => $document->id, 'slug' => \Illuminate\Support\Str::slug($document->title)])}}"/>
@endsection

@section('content')
    @php($reviewingOriginals = isset($admin['originals']))
    @php($viewerFiles = $admin['originals'] ?? $document->files)
    @php($localFiles = $reviewingOriginals || \App\Models\File::usesLocalPublication())
    @php($privateFiles = !$localFiles && auth()->user()?->can('access-portal') && !app(\App\Support\PortalAccess::class)->isOpen())
    <div class="px-4">
        <div class="container mx-auto bg-white mb-8">
            <h1 class="text-3xl mb-4 font-bold">{{ $document->title }}</h1>
            @if($document->redacted_at)
                <div class="mb-4">
                    <x-bladewind.alert type="info" shade="faint">
                        Dokumendi tekstist on isikuandmete kaitseks eemaldatud eraisikute andmed ({{ $document->redacted_at->format('d.m.Y') }}).
                        Täielik dokument on kättesaadav algsest dokumendiregistrist.
                    </x-bladewind.alert>
                </div>
            @endif
            @if(session('success'))
                <div class="mb-4">
                    <x-bladewind.alert type="success">{{ session('success') }}</x-bladewind.alert>
                </div>
            @endif
            @if(session('error'))
                <div class="mb-4">
                    <x-bladewind.alert type="error">{{ session('error') }}</x-bladewind.alert>
                </div>
            @endif

            <div class="grid grid-cols-2 gap-4">
                <div class="md:col-span-1 col-span-2">
                    <x-bladewind.table compact="true" divider="thin" hover_effect="false">
                        <tr>
                            <td class="text-right">Dokumendiregister</td>
                            <td class="!text-gray-900">{{ $document->organisation->name }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Viit</td>
                            <td class="!text-gray-900">{{ $document->reference }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Registreeritud</td>
                            <td class="!text-gray-900">{{ $document->registration_date->format('d.m.Y') }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Sünkroonitud</td>
                            <td class="!text-gray-900">{{ $document->created_at->format('d.m.Y') }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Liik</td>
                            <td class="!text-gray-900">{{ $document->type }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Funktsioon</td>
                            <td class="!text-gray-900">{{ $document->function }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Sari</td>
                            <td class="!text-gray-900">{{ $document->series }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Toimik</td>
                            <td class="!text-gray-900">
                                {{ $document->dossier }}
                            </td>
                        </tr>
                        <tr>
                            <td class="text-right">Juurdepääsupiirang</td>
                            <td class="!text-gray-900">{{ $document->restriction }}</td>
                        </tr>
                        @if($admin)
                            <tr>
                                <td class="text-right">Allika seis (admin)</td>
                                <td class="!text-gray-900">
                                    @if($state = $document->remoteState)
                                        {{ $state->statusLabel() }}
                                        @if($state->remote_restriction_basis) — {{ $state->remote_restriction_basis }} @endif
                                        @if($state->personal_data_restriction) <span class="text-red-700 font-semibold">isikuandmed (p 12)</span> @endif
                                        @if($state->checked_at) <span class="text-gray-500">(kontrollitud {{ $state->checked_at->format('d.m.Y H:i') }})</span> @endif
                                        @if($state->check_error_count) <span class="text-orange-700">{{ $state->check_error_count }} viga järjest</span> @endif
                                    @else
                                        <span class="text-gray-500">ei kontrollita (allikas piiratud juba kogumisel)</span>
                                    @endif
                                    @unless($document->visible) · <span class="text-red-700">peidetud</span> @endunless
                                </td>
                            </tr>
                        @endif
                        @if($admin && !$admin['busy'])
                            <tr>
                                <td class="text-right">Isikuandmed (admin)</td>
                                <td class="!text-gray-900">
                                    @php($piiAssessment = $document->latestPiiAssessment)
                                    @if($piiAssessment)
                                        <a class="underline" href="#isikuandmed">
                                            <x-bladewind.tag :label="$piiAssessment->bandLabel()" :color="$piiAssessment->bandColor()"/>
                                            {{ $piiAssessment->recommendationLabel() }}
                                        </a>
                                        @if($piiAssessment->extraction)
                                            <span class="text-gray-500">· {{ $piiAssessment->extraction->subjects->filter(fn($s) => !$s->isKeep())->count() }} eraisikut / {{ $piiAssessment->extraction->subjects->count() }} isikut</span>
                                        @endif
                                    @elseif($document->latestPiiExtraction)
                                        <a class="underline" href="#isikuandmed">ekstraktsioon: {{ $document->latestPiiExtraction->statusLabel() }}</a>
                                    @elseif(auth()->user()->can('manage-portal'))
                                        <form method="post" action="{{ route('pii.extract', $document) }}" class="inline">@csrf
                                            <button class="underline text-blue-700">Kontrolli isikuandmeid</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endif
                        <tr>
                            <td class="text-right">Adressaat</td>
                            <td class="!text-gray-900">{{ $document->to }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Saabumis/saatmisviis</td>
                            <td class="!text-gray-900">{{ $document->to }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Vastutaja</td>
                            <td class="!text-gray-900">{{ $document->responsible }}</td>
                        </tr>
                        <tr>
                            <td class="text-right">Originaal</td>
                            <td class="!text-gray-900">
                                <a target="_blank"
                                   class="text-blue-500 hover:underline cursor-pointer"
                                   href="{{$document->url}}"
                                >Ava uues aknas</a>
                            </td>
                        </tr>
                        @if($lia ?? null)
                            <tr>
                                <td class="text-right">Õigustatud huvi</td>
                                <td class="!text-gray-900">
                                    Õigustatud huvi alusel isikuandmete töötlemiseks on dokumendi kohta koostatud õigustatud huvi hinnang.
                                    <a href="#"
                                       class="text-blue-500 hover:underline cursor-pointer whitespace-nowrap"
                                       onclick="showModal('legitimate-interest'); return false;">Vaata hinnangut</a>
                                </td>
                            </tr>
                        @endif
                        @can('submit-takedowns')
                            <tr>
                                <td></td>
                                <td>
                                    <a href="#"
                                       class="text-blue-500 hover:underline cursor-pointer"
                                       onclick="showModal('takedown-request')">
                                        Taotle dokumendi eemaldamist või parandamist
                                    </a>
                                </td>
                            </tr>
                        @endcan
                    </x-bladewind.table>
                </div>
                <div class="md:col-span-1 col-span-2">
                    @if($admin['busy'] ?? false)
                        <div id="isikuandmed" role="status" class="mb-4">
                            Dokumenti töödeldakse. Pärast töötlemist värskenda lehte.
                            <a class="underline" href="{{ route('pipeline.index', ['document' => $document->id, 'state' => 'all']) }}">Töötlemise ülevaade</a>
                            @if($reviewingOriginals)
                                <a class="underline" href="#originaalid">Originaalfailid</a>
                            @endif
                        </div>
                    @elseif($admin)
                        @include('admin.document-panel')
                    @endif
                    @if($lia ?? null)
                        <x-bladewind.modal
                            name="legitimate-interest"
                            title="Õigustatud huvi hinnang"
                            size="large"
                            show_action_buttons="false">
                            <div class="text-sm text-gray-700 mt-2 max-h-[70vh] overflow-y-auto">
                                @foreach($lia['sections'] as $section)
                                    <h3 class="font-semibold text-gray-900 mt-4 first:mt-0">{{ $section['title'] }}</h3>
                                    @foreach($section['paragraphs'] as $paragraph)
                                        <p class="mt-2">{{ $paragraph }}</p>
                                    @endforeach
                                @endforeach
                            </div>
                        </x-bladewind.modal>
                    @endif
                    @can('submit-takedowns')
                        <div class="container mx-auto bg-white mb-8">
                            <x-bladewind.modal
                                name="takedown-request"
                                title="Dokumendi eemaldamise taotlus"
                                size="medium"
                                show_action_buttons="false">
                                <div class="text-sm text-gray-500 mt-2">
                                    <p class="mb-4">
                                        Palun tutvuge <a href="/projektist" class="underline">isikuandmete töötlemise põhimõtetega</a>.
                                    </p>
                                    <p class="mb-4">
                                        Kui dokument sisaldab teie isikuandmeid, on teil IKÜM Art 21 alusel õigus
                                        esitada isikuandmete töötlemisele vastuväide. Kuna töötleme avalikes dokumentides
                                        sisalduvaid andmeid avalikes huvides, selgitage vastuväites lühidalt, miks
                                        teie konkreetsest olukorrast tulenevalt ei peaks neid isikuandmeid sellisel viisil töötlema.
                                    </p>
                                    <p class="mb-4">
                                        Pärast taotluse esitamist saadame teie e-posti aadressile 6-kohalise kinnituskoodi.
                                        Taotlus vaadatakse läbi pärast e-posti aadressi kinnitamist.
                                    </p>
                                </div>


                                @if($errors->any())
                                    <div class="mb-4">
                                        <x-bladewind.alert type="error">
                                            <ul class="list-disc list-inside">
                                                @foreach($errors->all() as $error)
                                                    <li>{{ $error }}</li>
                                                @endforeach
                                            </ul>
                                        </x-bladewind.alert>
                                    </div>
                                @endif

                                <form action="{{ route('takedowns.store', $document) }}" method="post">
                                    @csrf
                                    <div class="grid grid-cols-2 gap-4">
                                        <div class="md:col-span-1 col-span-2">
                                            <x-bladewind.input
                                                name="author_name"
                                                label="Teie nimi"
                                                required="true"
                                                selected_value="{{ old('author_name') }}"/>
                                        </div>
                                        <div class="md:col-span-1 col-span-2">
                                            <x-bladewind.input
                                                name="author_email"
                                                type="email"
                                                label="Teie e-post"
                                                required="true"
                                                selected_value="{{ old('author_email') }}"/>
                                        </div>
                                    </div>
                                    <x-bladewind.select
                                        name="legal_basis"
                                        required="true"
                                        placeholder="Õiguslik alus"
                                        data="manual"
                                        selected_value="{{ old('legal_basis') }}">
                                        @foreach(\App\Models\TakedownRequest::LEGAL_BASES as $basis)
                                            <x-bladewind.select.item :label="$basis" :value="$basis"/>
                                        @endforeach
                                    </x-bladewind.select>
                                    <x-bladewind.textarea
                                        name="objection_note"
                                        label="Selgitus"
                                        rows="4"
                                        selected_value="{{ old('objection_note') }}"></x-bladewind.textarea>
                                    <x-bladewind.button can_submit="true">
                                        Esita taotlus
                                    </x-bladewind.button>
                                </form>
                            </x-bladewind.modal>

                            @if($errors->any())
                                <script>
                                    document.addEventListener('DOMContentLoaded', () => showModal('takedown-request'));
                                </script>
                            @endif
                        </div>
                    @endcan

                    @if($document->ai_title)
                        <div class="ai-summary">
                            <div class="text-sm text-gray-400">AI kokkuvõte</div>
                            <div class="text-lg font-bold mb-2">{{$document->ai_title}}</div>
                            <div class="">{!! clean($document->ai_summary, 'ai_summary') !!}</div>
                        </div>
                    @elseif(auth()->user()?->can('manage-portal'))
                        @php($summaryContentLength = strlen($document->getContentsForSummary()))
                        @if($summaryContentLength < 16000 && $summaryContentLength > 100)
                            <div class="flex justify-center">
                                <form action="{{route('summarize', $document->id)}}" id="summarize-form" method="post">
                                    @csrf
                                    <x-bladewind.button
                                        size="small"
                                        has_spinner="true"
                                        can_submit="true"
                                        id="summarize"
                                        name="summarize"
                                        onclick="document.querySelector('#summarize-form').submit();document.querySelector('#summarize').disabled = true; document.querySelector('#summarize').classList.add('cursor-not-allowed'); document.querySelector('#summarize').classList.add('disabled');"
                                    >
                                        Loo AI kokkvõte
                                    </x-bladewind.button>
                                </form>
                            </div>
                        @elseif(strlen($document->getContentsForSummary()) < 10)
                            <x-bladewind.alert>
                                Puudub kokkuvõetav sisu
                            </x-bladewind.alert>
                        @else
                            <x-bladewind.alert>Dokument on kokkuvõtte tegemiseks liiga mahukas
                                ({{mb_strlen($document->getContentsForSummary())}} tm).
                            </x-bladewind.alert>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        <hr class="mb-4">
        @if($viewerFiles->count())
            <div class="container mx-auto">
                <h2 @if($reviewingOriginals) id="originaalid" @endif class="text-2xl font-bold mb-4">Failid</h2>
                @if($privateFiles)
                    <p id="file-session-error" role="alert" hidden>Failidele juurdepääsu ei õnnestunud kinnitada. Laadi leht uuesti või logi uuesti sisse.</p>
                @endif
            </div>
            <div class="grid gap-4 grid-cols-4">
                <div class="md:col-span-1 col-span-4">
                    <div class="file-tree p-2 pl-0 pt-0">
                        @foreach($viewerFiles->whereNull('parent_id') as $file)
                            <x-file-list-item
                                :file="$file"
                                :parent="null"
                                :depth="0"
                            ></x-file-list-item>
                        @endforeach
                    </div>
                </div>
                <div class="md:col-span-3 col-span-4">
                    @foreach($viewerFiles as $file)
                        @php($fileUrl = $reviewingOriginals ? route('document.original', [$document, $file->revision_id, $file->id]) : $file->url)
                        @if($privateFiles && !$admin && $fileUrl)
                            @php($fileUrl .= '?file_id='.$file->id)
                        @endif
                        <div data-file-id="{{$file->id}}" class="hidden">
                            <x-bladewind.card>
                                <x-slot:header>
                                    <div class="flex px-4 pt-5 pb-3">
                                        <div
                                            class="uppercase tracking-wide text-xs text-gray-500/90 mb-2">
                                            @if($fileUrl)
                                                <a
                                                    class="underline"
                                                    href="{{$fileUrl}}">{{$file->name}}</a>
                                            @else
                                                <span title="Originaalfail on eemaldatud">{{$file->name}}</span>
                                            @endif
                                        </div>
                                        <div
                                            class="uppercase tracking-wide text-xs text-gray-500/90 mb-2 ml-auto flex items-center">
                                            <button
                                                class="mr-4 font-bold uppercase tracking-wide"
                                                id="switch-preview-{{$file->id}}">Eelvaade
                                            </button>
                                            <button
                                                class="mr-4 uppercase tracking-wide"
                                                id="switch-text-{{$file->id}}"
                                            >Tekst
                                            </button>
                                            @if($localFiles && $fileUrl)
                                                <a href="{{ $fileUrl }}?download=1" class="underline" download>Laadi alla</a>
                                            @endif
                                            @if(!$reviewingOriginals && auth()->user()?->can('manage-portal'))
                                                <form action="{{route('file.replace', $file)}}" method="post"
                                                      enctype="multipart/form-data" style="display: inline;">
                                                    @csrf
                                                    <label
                                                        class="cursor-pointer inline-flex items-center px-2 py-1 bg-blue-500 text-white text-xs rounded hover:bg-blue-600">
                                                        <x-bladewind.icon name="arrow-path"/>
                                                        <input type="file" name="file" class="hidden"
                                                               onchange="if(confirm('Replace this file?')) this.form.submit();">
                                                    </label>
                                                </form>
                                                <form action="{{route('file.destroy', $file)}}" method="post"
                                                      style="display: inline;">
                                                    @method('DELETE')
                                                    @csrf
                                                    <x-bladewind.button
                                                        size="tiny"
                                                        can_submit="true"
                                                        color="red"
                                                        onclick="return confirm('Are you sure you want to delete this file?');"
                                                    >
                                                        <x-bladewind.icon name="trash"/>
                                                    </x-bladewind.button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                </x-slot:header>
                                <div class="p-4 pt-2" style="min-height: 90vh">
                                    <div class="primary-content" id="preview-{{$file->id}}">
                                        @if($file->isWithheld())
                                            <x-bladewind.alert type="info" shade="faint">Originaalfail on isikuandmete kaitseks eemaldatud. Redigeeritud tekst on saadaval vahekaardil „Tekst“.</x-bladewind.alert>
                                        @elseif($file->redacted_location)
                                            @if(\Illuminate\Support\Str::endsWith($file->redacted_location, '.pdf'))
                                                <iframe {{ $privateFiles ? 'data-file-src' : 'src' }}="{{$fileUrl}}" style="width: 100%; height: 90vh"></iframe>
                                            @else
                                                <pre style="white-space: pre-wrap;">{{$file->contents}}</pre>
                                            @endif
                                        @elseif(($privateFiles || $localFiles) && in_array($file->getExtension(), ['doc', 'docx', 'xlsx'], true))
                                            <p>Office’i faili vaatamiseks <a class="underline" href="{{ $fileUrl }}">laadi fail alla</a>.</p>
                                        @else
                                        @switch($file->getExtension())
                                            @case('asice')
                                            @case('bdoc')
                                                <h3 class="text-bold mb-3">Digiallkirjad</h3>
                                                <div class="mb-2 text-gray-400">Allkirjade kehtivust ei ole
                                                    kontrollitud.
                                                </div>
                                                @foreach($file->signatures as $signature)
                                                    <div>
                                                        <strong class="mr-2">{{$signature->name}}</strong>
                                                        <span class="mr-2">{{$signature->pno}}</span>
                                                        <span class="mr-2">{{$signature->signing_time}}</span>
                                                    </div>
                                                @endforeach

                                                @break
                                            @case('pdf')
                                                <iframe {{ $privateFiles ? 'data-file-src' : 'src' }}="{{$fileUrl}}" style="width: 100%; height: 90vh"></iframe>
                                                @break
                                            @case('doc')
                                            @case('docx')
                                            @case('xlsx')
                                                <iframe
                                                    src="about:blank"
                                                    data-office-src="https://view.officeapps.live.com/op/view.aspx?src={!! urlencode($fileUrl) !!}"
                                                    class="office-iframe"
                                                    style="width: 100%; height: 90vh"></iframe>
                                                @break
                                            @default
                                                @if($file->isImage() && !in_array($file->getExtension(), ['tif', 'tiff'], true))
                                                    <img {{ $privateFiles ? 'data-file-src' : 'src' }}="{{$fileUrl}}" alt="{{$file->name}}">
                                                @elseif($file->html)
                                                    {!! clean($file->html, 'document_html') !!}
                                                @else
                                                    <pre style="white-space: pre-wrap;">{{$file->contents}}</pre>
                                                @endif
                                                @break
                                        @endswitch
                                        @endif
                                    </div>
                                    <div class="secondary-content" id="text-{{$file->id}}">
                                        @if($file->getExtension() === 'pdf' && $file->html)
                                            {!! clean($file->html, 'document_html') !!}
                                        @else
                                            {!! nl2br(e($file->contents)) !!}
                                        @endif
                                    </div>
                                </div>
                            </x-bladewind.card>
                        </div>
                    @endforeach
                </div>
            </div>
        @elseif($document->restriction === 'Avalik' && auth()->user()?->can('manage-portal'))
            <div class="container mx-auto mb-8">
                <form action="{{route('document.reindex', $document)}}" method="post" id="reindex">
                    @csrf
                    <x-bladewind.button
                        size="tiny"
                        can_submit="true"
                        id="reindex-btn"
                        onclick="document.querySelector('#reindex').submit();document.querySelector('#reindex-btn').disabled = true; document.querySelector('#reindex-btn').classList.add('cursor-not-allowed'); document.querySelector('#reindex-btn').classList.add('disabled');"
                    >
                        <x-bladewind.icon
                            name="arrow-path"/>
                        Lae failid uuesti
                    </x-bladewind.button>
                </form>
            </div>
        @endif
        @if($document->topic)
            <div class="container mx-auto mt-8">
                <h2 class="text-2xl font-bold mb-4">Seosed</h2>
            </div>
            <x-docs-table
                :documents="$document->topic->documents->filter(fn ($d) => $d->id !== $document->id && ($d->visible || $admin))"
            ></x-docs-table>
        @endif
    </div>

@stop


@section('script')
    <script>
        @if($privateFiles && $viewerFiles->isNotEmpty())
        fileSession.then(ready => {
            if (!ready) {
                document.getElementById('file-session-error').hidden = false;
                return;
            }
            document.querySelectorAll('[data-file-src]').forEach(el => el.src = el.dataset.fileSrc);
        });
        @endif

        function setOfficeIframe(iframe, url) {
            try {
                iframe.contentWindow.location.replace(url);
            } catch (e) {
                iframe.src = url;
            }
        }

        function showFile(id) {
            document.querySelectorAll('[data-file-id]').forEach((el) => {
                el.classList.add('hidden');
                el.querySelectorAll('iframe.office-iframe').forEach((iframe) => {
                    if (iframe.dataset.officeLoaded === '1') {
                        setOfficeIframe(iframe, 'about:blank');
                        iframe.dataset.officeLoaded = '0';
                    }
                });
            });
            const target = document.querySelector('[data-file-id="' + id + '"]');
            target.classList.remove('hidden');
            target.querySelectorAll('iframe.office-iframe').forEach((iframe) => {
                if (iframe.dataset.officeLoaded !== '1') {
                    setOfficeIframe(iframe, iframe.dataset.officeSrc);
                    iframe.dataset.officeLoaded = '1';
                }
            });
            document.querySelectorAll('[data-file-list-id]').forEach((el) => el.classList.remove('font-bold'));
            document.querySelector('[data-file-list-id="' + id + '"]').classList.add('font-bold');
        }

        function showPreview(id) {
            document.querySelector('#switch-text-' + id).classList.remove('font-bold');
            document.querySelector('#switch-preview-' + id).classList.add('font-bold');
            document.querySelector('#text-' + id).classList.add('hidden');
            document.querySelector('#preview-' + id).classList.remove('hidden');
        }

        function showText(id) {
            document.querySelector('#switch-preview-' + id).classList.remove('font-bold');
            document.querySelector('#switch-text-' + id).classList.add('font-bold');
            document.querySelector('#preview-' + id).classList.add('hidden');
            document.querySelector('#text-' + id).classList.remove('hidden');
        }

        @php($firstFileId = ($viewerFiles->whereNotNull('contents')->first() ?? $viewerFiles->first())?->id)
        @if($firstFileId)
        document.addEventListener('DOMContentLoaded', () => {
            showFile({{ $firstFileId }});
        });
        @endif
        document.addEventListener('DOMContentLoaded', () => {
            @foreach($viewerFiles as $file)
            document.querySelector('#switch-preview-{{$file->id}}').addEventListener('click', () => {
                showPreview({{$file->id}});
            });
            document.querySelector('#switch-text-{{$file->id}}').addEventListener('click', () => {
                showText({{$file->id}});
            });
            showPreview({{$file->id}});

            if (document.querySelector('#text-{{$file->id}}').textContent.trim() === '') {
                document.querySelector('#switch-text-{{$file->id}}').classList.add('hidden');
            }
            @endforeach
        });
    </script>
@endsection
