{{-- The files of a post's document: «Tệp văn bản» of an official document (the first is the main one, the others its
     annexes), or with $one «Tệp tài liệu» of the document library (EditsLegalDocument). $docCard: legalCard() or
     libraryCard(). The files are the library's: the shared picker adds and replaces them; what is refused about them is
     said here, and the button that picks takes the focus. --}}
@php
    $hint = 'm-0 text-caption text-text-muted [overflow-wrap:anywhere]';
    $says = static fn (string ...$ids): string => implode(' ', array_filter($ids));
    $docWords = static fn (string $key): string => \App\Modules\Admin\Support\SectionWords::text($one ? \App\Modules\Cms\Support\DocumentLibrary::KEY : null, 'legal_documents.'.$key);
    $noFiles = $docCard['files'] === [];
    $filesError = $errors->has('legalFiles') ? 'entry-legal-files-e' : '';
    $full = ! $one && count($docCard['files']) >= \App\Modules\Cms\Support\LegalDocumentFiles::MAX_FILES;
@endphp
<section class="{{ $card }} flex flex-col gap-3 px-5 py-4" aria-labelledby="entry-legal-files-h" data-legal-files data-picker-home>
    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
        <h2 id="entry-legal-files-h" tabindex="-1" @if ($filesError !== '') aria-describedby="{{ $filesError }}" @endif class="{{ $cardTitle }}">{{ $docWords('ed.files') }}</h2>
        @if ($one && $docCard['read'])
            <x-bs-admin::badge color="secondary" soft>{{ __('document_library.view_only') }}</x-bs-admin::badge>
        @else
            <span class="{{ $hint }}">{{ $docWords('ed.files_note') }}</span>
        @endif
    </div>
    @if ($one)
        @if ($docCard['why'] !== null)
            <p id="entry-legal-ro" class="{{ $hint }}">{{ $docCard['why'] }}</p>
        @endif
        @include('admin::livewire.entries.partials.document-newer')
    @endif
    @if ($noFiles)
        <p class="m-0 flex items-start gap-2 rounded-md border border-dashed border-border-input px-3 py-2.5 text-small text-text-muted">
            <x-bs-admin::icon name="ri-upload-2" :class="$glyph" /><span>{{ $docWords('ed.files_none') }}</span>
        </p>
    @else
        <ul class="m-0 flex list-none flex-col gap-2 p-0">
            @foreach ($docCard['files'] as $i => $file)
                <li wire:key="legal-file-{{ $file['ulid'] }}" class="flex flex-wrap items-center gap-3 rounded-md border border-border px-3 py-2.5" data-legal-file>
                    <x-bs-admin::icon :name="$file['kind'] === 'PDF' || $file['kind'] === '' ? 'ri-file-pdf-2' : 'ri-image'" class="size-6 shrink-0 {{ $file['kind'] === 'PDF' ? 'text-danger-text' : 'text-primary-text' }}" />
                    <span class="flex min-w-0 flex-1 basis-48 flex-col">
                        <b class="font-semibold text-text [overflow-wrap:anywhere]">{{ $file['name'] }}</b>
                        <span class="text-caption text-text-muted">{{ implode(' · ', array_filter([$one ? '' : __($i === 0 ? 'legal_documents.ed.file_main' : 'legal_documents.ed.file_annex', ['n' => $i]), $file['kind'], $file['size']])) }}</span>
                    </span>
                    @unless ($docCard['read'])
                        <span class="flex flex-wrap gap-2">
                            @if ($i > 0)
                                <x-bs-admin::button variant="outline" color="neutral" size="sm" wire:click="makeMainLegalFile('{{ $file['ulid'] }}')" aria-label="{{ __('legal_documents.ed.make_main_aria', ['name' => $file['name']]) }}">{{ __('legal_documents.ed.make_main') }}</x-bs-admin::button>
                            @endif
                            @if ($docCard['mayPick'])
                                <x-bs-admin::button :id="$one ? 'entry-legal-add' : null" :data-picker-focus="$one" variant="outline" color="neutral" size="sm" wire:island="mediaPicker" wire:click="openLegalPicker('{{ $file['ulid'] }}')" aria-label="{{ __('legal_documents.ed.replace_aria', ['name' => $file['name']]) }}" :aria-describedby="$one && $filesError !== '' ? $filesError : null">{{ __('legal_documents.ed.replace') }}</x-bs-admin::button>
                            @endif
                            <x-bs-admin::button variant="ghost" color="neutral" size="sm" wire:click="dropLegalFile('{{ $file['ulid'] }}')" aria-label="{{ __('legal_documents.ed.drop_aria', ['name' => $file['name']]) }}">{{ __('legal_documents.ed.drop') }}</x-bs-admin::button>
                        </span>
                    @endunless
                </li>
            @endforeach
        </ul>
    @endif
    @error('legalFiles') <x-bs-admin::field-error id="entry-legal-files-e">{{ $message }}</x-bs-admin::field-error>
        @if ($one && $docCard['source'] !== null)
            <div>
                <x-bs-admin::button variant="outline" color="neutral" size="sm" :href="$docCard['source']['href']" :attributes="new \Illuminate\View\ComponentAttributeBag($docCard['source']['ask'])" data-legal-source>{{ $docCard['source']['label'] }}</x-bs-admin::button>
            </div>
        @endif
    @enderror
    @if ($legalUndo !== null && ! $docCard['read'])
        <x-bs-admin::alert color="info" icon="ri-delete-bin" role="status">
            <div class="flex flex-wrap items-center gap-2">
                <span class="min-w-0 flex-1 basis-60 [overflow-wrap:anywhere]">{{ __('legal_documents.ed.dropped', ['name' => $legalUndo['name']]) }}</span>
                <x-bs-admin::button id="entry-legal-undo" variant="outline" color="neutral" size="sm" wire:click="undoLegalFile">{{ __('legal_documents.ed.undo') }}</x-bs-admin::button>
            </div>
        </x-bs-admin::alert>
    @endif
    @if (! $docCard['read'] && $docCard['mayPick'] && ($noFiles || ! $one))
        <div class="flex flex-col items-start gap-1.5">
            <x-bs-admin::button id="entry-legal-add" variant="outline" color="neutral" wire:island="mediaPicker" wire:click="openLegalPicker" :disabled="$full" aria-describedby="{{ $says('entry-legal-add-h', $filesError) }}" data-picker-focus>
                <x-bs-admin::icon name="ri-upload-2" :class="$glyph" />{{ $docWords($noFiles ? 'ed.add_first' : 'ed.add_annex') }}
            </x-bs-admin::button>
            <p id="entry-legal-add-h" class="{{ $hint }}">{{ $docWords($full ? 'ed.files_full' : 'ed.files_hint') }}</p>
        </div>
    @endif
</section>
