@php
    // «Dữ liệu & Phục hồi», group «Xuất dữ liệu» (board «Khung quản trị», section `backup`): two selects, the
    // action row and the note under it. The row's own line says how the newest export stands, read out by
    // the live region beside it when it changes; its one button stays the same element in every state, so the focus stays on it:
    // «Tạo bản xuất», «Đang tạo…» (nothing to press), «Tải về». The line keeps room for two rows of text, so the
    // row does not jump as it changes.
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $label = 'text-[calc(0.8125rem+var(--user-text-boost))] font-medium text-text-strong';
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
        $fixed = $act !== 'create';
    @endphp
    <section class="@container/dx flex min-w-0 flex-col gap-4" aria-labelledby="dx-h" data-export-state="{{ $row['state'] }}">
        <h2 id="dx-h" class="m-0 text-[calc(1rem+var(--user-text-boost))] leading-[1.4] font-semibold text-text-strong">{{ __('site_export.screen.group') }}</h2>

        <div class="grid grid-cols-1 gap-4 @min-[36rem]/dx:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-1.5">
                <label for="dx-scope" class="{{ $label }}">{{ __('site_export.screen.scope') }}</label>
                <select id="dx-scope" wire:model="scope" @disabled($fixed) class="field w-full rounded-md border border-border-input bg-surface px-3">
                    <option value="content">{{ __('site_export.screen.scope_content') }}</option>
                </select>
            </div>
            <div class="flex min-w-0 flex-col gap-1.5">
                <label for="dx-format" class="{{ $label }}">{{ __('site_export.screen.format') }}</label>
                <select id="dx-format" wire:model="format" @disabled($fixed) class="field w-full rounded-md border border-border-input bg-surface px-3">
                    <option value="archive">{{ __('site_export.screen.format_archive') }}</option>
                    <option value="csv">{{ __('site_export.screen.format_csv') }}</option>
                </select>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-md border border-border bg-surface-muted px-4 py-3">
            <div class="min-w-0 flex-[1_1_16em]">
                <p class="m-0 font-medium break-words text-text-strong">{{ __('site_export.screen.create') }}</p>
                <div id="dx-says" class="mt-0.5 min-h-[3.25em] max-w-[46rem] text-caption leading-relaxed [overflow-wrap:anywhere]">
                    <p @class(['m-0', 'text-danger-text' => $row['state'] === 'failed', 'text-text-muted' => $row['state'] !== 'failed'])>{{ $row['says'] }}</p>
                    @if ($support)
                        <p class="m-0 text-text">{{ __('admin.support.locked') }}</p>
                    @endif
                </div>
                <x-bs-admin::sr-live>{{ $row['says'] }}</x-bs-admin::sr-live>
                @if ($busy)
                    <span wire:poll.5s.visible wire:key="dx-poll" class="-mt-px block h-px" aria-hidden="true"></span>
                @endif
            </div>
            <x-bs-admin::button variant="outline" color="secondary" class="max-w-full" id="dx-go" aria-describedby="dx-says"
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

        <x-bs-admin::alert color="info" icon="ri-information" role="note">{{ __('site_export.screen.note') }}</x-bs-admin::alert>
    </section>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</x-bs-admin::settings-shell>
@endif
</div>
