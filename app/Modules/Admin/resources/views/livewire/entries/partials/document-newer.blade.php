@if ($docCard['newer'] !== null && ! $docCard['read'])
    {{-- Somebody else changed the facts or files meanwhile (Editor::$legalNewer): both versions side by side, in the
         words and with the choices of the text's own question. Taken, the typed one stays in sight with its way back. --}}
    @php $taken = $docCard['newer']['taken']; @endphp
    <x-bs-admin::alert :color="$taken ? 'info' : 'warning'" icon="ri-user-shared" :role="$taken ? 'status' : 'alert'" id="entry-legal-newer" wire:key="legal-newer-{{ $taken ? 'taken' : 'ask' }}">
        <div class="flex min-w-0 flex-col gap-2 [overflow-wrap:anywhere]">
            <span>{{ \App\Modules\Admin\Support\SectionWords::text($one ?? false ? \App\Modules\Cms\Support\DocumentLibrary::KEY : null, 'legal_documents.'.($taken ? 'ed.newer_taken' : 'ed.newer')) }}</span>
            @if ($docCard['newer']['rows'] !== [])
                <ul class="m-0 flex list-none flex-col gap-1.5 p-0">
                    @foreach ($docCard['newer']['rows'] as $row)
                        <li class="flex flex-col">
                            <b class="font-semibold text-text-strong">{{ $row['label'] }}</b>
                            <span class="text-text-strong">{{ __('entries.ed.stale_mine', ['value' => $row['mine']]) }}</span>
                            <span class="text-text-strong">{{ __('entries.ed.stale_theirs', ['value' => $row['theirs']]) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <div class="flex flex-wrap gap-2">
                @if ($taken)
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" wire:click="keepMyLegal">{{ __('legal_documents.ed.undo') }}</x-bs-admin::button>
                @else
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" wire:click="takeNewerLegal">{{ __('entries.ed.stale_take') }}</x-bs-admin::button>
                    <x-bs-admin::button variant="outline" color="neutral" size="sm" wire:click="keepMyLegal">{{ __('entries.ed.stale_keep') }}</x-bs-admin::button>
                @endif
            </div>
        </div>
    </x-bs-admin::alert>
@endif
