@php
    // «Dữ liệu & Phục hồi», group «Xuất dữ liệu» (board «Khung quản trị», section `backup`): two selects, the
    // action row, the files of an export of several under it, and the notes. A format with one choice is locked
    // and its (i) says why. The row's own line says how the newest export stands, read out by the live region
    // beside it when that changes (not the counts under it, which move every few seconds); its one button stays
    // the same element in every state, so the focus stays on it: «Tạo bản xuất», «Đang tạo…» (nothing to
    // press), «Tải về». With several files the board draws no button there: it is shown only while it holds the
    // focus. «Đã bấm tải» is the browser's alone, for this visit. Alone, the line keeps room for two rows of text, so
    // the row does not jump as it changes.
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $label = 'text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong';
    $labelRow = 'flex min-h-control items-center gap-x-[7px] max-md:min-h-7';
@endphp
<div>
@if ($refusal !== null)
    @include('admin::livewire.noperm', [
        'title' => __('site_export.screen.title'),
        'heading' => __('site_export.screen.noperm_title'),
        'text' => $refusal,
    ])
@else
<x-bs-admin::settings-shell active="backup">
    @php
        $busy = in_array($row['state'], ['queued', 'running'], true);
        // the selects are held while an export is made or offered, and while nothing may be pressed
        $fixed = $row['act'] !== 'create' || $act !== 'create';
        // the scope of an export this member is not offered is still the one shown
        $choices = in_array($scope, $scopes, true) ? $scopes : [$scope, ...$scopes];
        $hint = match ($scope) {
            'media' => __('site_export.screen.'.(count($scopes) > 1 ? 'format_media_hint' : 'format_media_only')),
            'site' => __('site_export.screen.format_site_hint'),
            default => null,
        };
    @endphp
    <section class="@container/dx flex min-w-0 flex-col gap-4" aria-labelledby="dx-h" data-export-state="{{ $row['state'] }}">
        <h2 id="dx-h" class="m-0 text-[calc(1rem+var(--user-text-boost))] leading-[1.4] font-semibold text-text-strong">{{ __('site_export.screen.group') }}</h2>

        <div class="grid grid-cols-1 gap-4 @min-[36rem]/dx:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-1.5">
                <span class="{{ $labelRow }}"><label for="dx-scope" class="{{ $label }}">{{ __('site_export.screen.scope') }}</label></span>
                <select id="dx-scope" wire:model.live="scope" @disabled($fixed) class="field w-full rounded-md border border-border-input bg-surface px-3">
                    @foreach ($choices as $choice)
                        <option value="{{ $choice }}" @selected($choice === $scope)>{{ __('site_export.screen.scope_'.$choice) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex min-w-0 flex-col gap-1.5" wire:key="dx-format-{{ $scope }}" x-data="{ info: false }">
                <span class="{{ $labelRow }}">
                    <label for="dx-format" class="{{ $label }}">{{ __('site_export.screen.format') }}</label>
                    @if ($hint !== null)
                        <button type="button" class="hit-area inline-flex size-control shrink-0 items-center justify-center rounded-md text-text-muted hover:text-primary-text aria-expanded:text-primary-text max-md:size-7"
                                x-on:click="info = ! info" aria-expanded="false" x-bind:aria-expanded="info ? 'true' : 'false'"
                                aria-controls="dx-format-hint" aria-label="{{ __('admin.gs.info_aria') }}">
                            <x-bs-admin::icon name="ri-information" class="size-ic-sm" />
                        </button>
                    @endif
                </span>
                @if ($hint !== null)
                    <div id="dx-format-hint" role="note" x-show="info" x-cloak
                         class="rounded-lg border border-border bg-surface px-3 py-2.5 text-caption leading-relaxed text-text [overflow-wrap:break-word]">{{ $hint }}</div>
                @endif
                <select id="dx-format" wire:model="format" @disabled($fixed || $hint !== null) @if ($hint !== null) aria-describedby="dx-format-hint" @endif
                        class="field w-full rounded-md border border-border-input bg-surface px-3">
                    @if ($scope === 'content')
                        <option value="archive" @selected($format === 'archive')>{{ __('site_export.screen.format_archive') }}</option>
                        <option value="csv" @selected($format === 'csv')>{{ __('site_export.screen.format_csv') }}</option>
                    @else
                        <option value="archive" selected>{{ __('site_export.screen.format_'.$scope) }}</option>
                    @endif
                </select>
            </div>
        </div>

        <div class="overflow-hidden rounded-md border border-border">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-3 bg-surface-muted px-4 py-3">
                <div class="min-w-0 flex-[1_1_16em]">
                    <p class="m-0 font-medium break-words text-text-strong">{{ __('site_export.screen.create') }}</p>
                    <div id="dx-says" @class(['mt-0.5 max-w-[46rem] text-caption leading-relaxed [overflow-wrap:anywhere]', 'min-h-[3.25em]' => $progress === null && ! $several])>
                        <p @class(['m-0', 'text-danger-text' => $row['state'] === 'failed', 'text-text-muted' => $row['state'] !== 'failed'])>{{ $row['says'] }}</p>
                        @if ($support)
                            <p class="m-0 text-text">{{ __('admin.support.locked') }}</p>
                        @elseif ($notYours)
                            <p data-not-yours class="m-0 text-text">{{ __('site_export.screen.not_yours') }}</p>
                        @endif
                    </div>
                    <x-bs-admin::sr-live>{{ $row['says'] }}</x-bs-admin::sr-live>
                    @if ($progress !== null || $several)
                        <p id="dx-sub" class="m-0 mt-0.5 max-w-[46rem] text-caption leading-relaxed text-text [overflow-wrap:anywhere]">{{ $progress['says'] ?? __('site_export.screen.many_sub') }}</p>
                    @endif
                    @if ($progress !== null)
                        <div role="progressbar" aria-label="{{ $progress['bar'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress['percent'] }}"
                             class="mt-1.5 h-1.5 overflow-hidden rounded-sm bg-border">
                            <div class="h-full rounded-sm bg-accent" style="width: {{ $progress['percent'] }}%"></div>
                        </div>
                    @endif
                    @if ($busy)
                        <span wire:poll.5s.visible wire:key="dx-poll" class="-mt-px block h-px" aria-hidden="true"></span>
                    @endif
                </div>
                <x-bs-admin::button variant="outline" color="secondary" @class(['max-w-full', 'not-focus:hidden' => $several]) id="dx-go" aria-describedby="dx-says"
                                    aria-disabled="{{ $act === 'none' ? 'true' : 'false' }}" data-act="{{ $act }}"
                                    data-href="{{ $act === 'download' ? route('admin.settings.backup.download', ['ulid' => $row['ulid']]) : '' }}"
                                    x-data="{ busy: false }" x-bind:aria-busy="busy ? 'true' : null"
                                    x-on:click="
                                        if (busy || $el.dataset.act === 'none') return;
                                        busy = true;
                                        if ($el.dataset.act === 'download') { window.location.assign($el.dataset.href); setTimeout(() => busy = false, 3000); return; }
                                        $wire.createExport().catch(() => {}).finally(() => busy = false);
                                    ">
                    @if ($busy)
                        <x-bs-admin::icon name="ri-loader-4" class="{{ $glyph }} animate-spin motion-reduce:animate-none" />{{ __('site_export.screen.making') }}
                    @elseif ($row['act'] === 'download')
                        <x-bs-admin::icon name="ri-download-2" class="{{ $glyph }}" />{{ __('site_export.screen.download') }}
                    @else
                        <x-bs-admin::icon name="ri-upload-cloud-2" class="{{ $glyph }}" />{{ __('site_export.screen.create') }}
                    @endif
                </x-bs-admin::button>
            </div>

            @if ($several)
                <ul wire:key="dx-files" x-data="{ got: {} }" data-files class="m-0 list-none p-0" aria-label="{{ __('site_export.screen.files_label') }}">
                    @foreach ($files as $at => $file)
                        <li class="flex flex-wrap items-center justify-between gap-x-3.5 gap-y-2 border-t border-border bg-surface px-4 py-2.5">
                            <div class="flex min-w-0 flex-[1_1_12em] items-center gap-3">
                                <span aria-hidden="true" class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary-text">
                                    {{-- ri-file-zip-line --}}
                                    <svg class="size-[min(1.5rem,calc(1rem+var(--user-text-boost)))]" viewBox="0 0 24 24" fill="currentColor"><path d="M20 22H4C3.44772 22 3 21.5523 3 21V3C3 2.44772 3.44772 2 4 2H20C20.5523 2 21 2.44772 21 3V21C21 21.5523 20.5523 22 20 22ZM19 20V4H5V20H19ZM14 12V17H10V14H12V12H14ZM12 4H14V6H12V4ZM10 6H12V8H10V6ZM12 8H14V10H12V8ZM10 10H12V12H10V10Z"/></svg>
                                </span>
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <span data-file-name class="font-medium text-text-strong">{{ $file['name'] }}</span>
                                    <span data-file-what class="text-caption text-text-muted [overflow-wrap:anywhere]">{{ $file['what'] }}</span>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-2.5">
                                <span data-file-got x-show="got[{{ $at }}]" x-cloak class="inline-flex items-center gap-1 text-caption font-medium text-success-text">
                                    <x-bs-admin::icon name="ri-check" class="size-ic-sm" />{{ __('site_export.screen.got') }}
                                </span>
                                @if ($file['url'] !== null)
                                    <x-bs-admin::button variant="outline" color="secondary" :href="$file['url']" :navigate="false" aria-label="{{ $file['label'] }}"
                                                        data-getting="{{ $file['getting'] }}" x-on:click="got[{{ $at }}] = true; $dispatch('dx-getting', $el.dataset.getting)">
                                        <x-bs-admin::icon name="ri-download-2" class="{{ $glyph }}" />{{ __('site_export.screen.download') }}
                                    </x-bs-admin::button>
                                @else
                                    <x-bs-admin::button variant="outline" color="secondary" aria-label="{{ $file['label'] }}" aria-disabled="true">
                                        <x-bs-admin::icon name="ri-download-2" class="{{ $glyph }}" />{{ __('site_export.screen.download') }}
                                    </x-bs-admin::button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        @if ($leftOut !== null)
            <x-bs-admin::alert color="warning" icon="ri-alert" role="note" data-left-out>{{ $leftOut }}</x-bs-admin::alert>
        @endif

        <x-bs-admin::alert color="info" icon="ri-information" role="note" data-export-note>{{ __('site_export.screen.'.($scope === 'content' ? 'note' : 'note_pictures')) }}</x-bs-admin::alert>
    </section>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
    {{-- «Đang tải tệp 2/4…», said in the browser: a download is a plain link, nothing goes to the component --}}
    <div x-data="{ said: null, seq: 0, hush(seq) { if (this.said && this.said.seq === seq) this.said = null } }"
         x-on:dx-getting.window="said = { text: $event.detail, tone: 'success', seq: ++seq }">
        <x-bs-admin::toast state="said" dismiss="hush" />
    </div>
</x-bs-admin::settings-shell>
@endif
</div>
