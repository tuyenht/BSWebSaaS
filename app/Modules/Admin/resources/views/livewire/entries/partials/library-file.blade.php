{{-- «Tệp» of the document library's list, one part per call ($part): the column's head, a row's cell, and the same
     words in the line under the name while the list is too narrow for the column. $library: libraryView(). --}}
@if ($part === 'head')
    <x-bs-admin::list.cell head col="file">{{ $words('entries.col_file') }}</x-bs-admin::list.cell>
@else
    @php $file = $library['files'][$entry->ulid] ?? null; @endphp
    @if ($part === 'cell')
        <x-bs-admin::list.cell col="file">
            @if ($file === null)
                <x-bs-admin::badge color="warning" soft pill data-no-file><x-bs-admin::icon name="ri-error-warning" class="size-ic-sm shrink-0" />{{ $words('entries.no_file') }}</x-bs-admin::badge>
            @else
                <span class="inline-flex items-center gap-1.5" data-file><x-bs-admin::icon :name="$file['pdf'] ? 'ri-file-pdf-2' : 'ri-image'" class="size-ic-sm shrink-0 {{ $file['pdf'] ? 'text-danger-text' : 'text-primary-text' }}" />{{ $file['label'] }}</span>
            @endif
        </x-bs-admin::list.cell>
    @elseif ($file === null)
        {{-- the mark takes a line of its own, under the group and the date --}}
        <span class="list-m order-5 basis-full" data-for="file"><x-bs-admin::badge color="warning" soft pill><x-bs-admin::icon name="ri-error-warning" class="size-ic-sm shrink-0" />{{ $words('entries.no_file') }}</x-bs-admin::badge></span>
    @else
        <span class="list-m" data-for="file">{{ $file['label'] }}</span>
    @endif
@endif
