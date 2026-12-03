{{-- Detail panel (handoff screen 8): preview + read-only attributes + editable per-locale alt.
     A 278px right rail ≥900px; below that it overlays the content (absolute, shadowed) so the
     grid isn't crushed. Receives $mp = mediaPickerState(); $mp['detail'] is the Media (with folder). --}}
@php($d = $mp['detail'])
<div class="flex w-[278px] shrink-0 flex-col overflow-auto border-l border-border bg-surface-muted
            max-[900px]:absolute max-[900px]:inset-y-0 max-[900px]:right-0 max-[900px]:z-10 max-[900px]:w-[300px] max-[900px]:max-w-[85%] max-[900px]:shadow-[-8px_0_24px_-12px_rgba(56,65,74,0.3)]">
    <div class="flex items-center justify-between border-b border-border py-1 pr-2 pl-4">
        <span class="text-[13px] font-semibold text-heading">{{ __('media.picker_detail_title') }}</span>
        <button type="button" wire:click="closePickerDetail" aria-label="{{ __('media.picker_detail_close') }}" title="{{ __('media.picker_detail_close') }}"
                class="hit-area inline-flex min-h-control min-w-control items-center justify-center rounded-md text-body-muted hover:text-body-text">
            <x-bs-admin::icon name="ri-close" class="size-4" />
        </button>
    </div>

    <div class="flex flex-col gap-3.5 p-4">
        <div class="relative aspect-[4/3] overflow-hidden rounded-[10px] border border-border bg-surface-hover">
            @if (str_starts_with($d->mime, 'image/'))
                {{-- 320w is plenty for a 278px panel — no need to pull the 640 variant. --}}
                <img src="{{ $mp['urls']->url($d->storage_key, 320) }}" alt="{{ $d->original_filename }}"
                     class="absolute inset-0 size-full object-cover" onerror="this.style.display='none'">
            @else
                @php($glyph = str_starts_with($d->mime, 'video/') ? ['ri-film', '#299cdb']
                    : (str_starts_with($d->mime, 'audio/') ? ['ri-music-2', '#8b5cf6']
                        : ($d->mime === 'application/pdf' ? ['ri-file-pdf-2', '#f06548'] : ['ri-file-excel-2', '#0ab39c'])))
                <span class="absolute inset-0 flex items-center justify-center" style="background: {{ $glyph[1] }}14;">
                    <x-bs-admin::icon :name="$glyph[0]" class="size-[46px]" style="color: {{ $glyph[1] }}" />
                </span>
            @endif
        </div>

        <div class="break-words text-[13.5px] font-semibold text-heading">{{ $d->original_filename }}</div>

        <div class="flex flex-col gap-[9px]">
            <div class="flex justify-between text-[12.5px]">
                <span class="text-body-muted">{{ __('media.picker_detail_dims') }}</span>
                <span class="text-body-text">{{ $d->width !== null ? $d->width.' × '.$d->height.' px' : '—' }}</span>
            </div>
            <div class="flex justify-between text-[12.5px]">
                <span class="text-body-muted">{{ __('media.picker_detail_size') }}</span>
                <span class="text-text">{{ \App\Modules\Shared\Support\Bytes::size((int) $d->size) }}</span>
            </div>
            <div class="flex justify-between text-[12.5px]">
                <span class="text-body-muted">{{ __('media.picker_detail_format') }}</span>
                <span class="uppercase text-body-text">{{ $d->extLabel() }}</span>
            </div>
            <div class="flex justify-between gap-3 text-[12.5px]">
                <span class="shrink-0 text-body-muted">{{ __('media.picker_detail_folder') }}</span>
                <span class="truncate text-body-text">{{ $d->folder?->name ?? __('media.picker_all_images') }}</span>
            </div>
            @if (($mp['detailUploader'] ?? null) !== null)
                <div class="flex justify-between gap-3 text-[12.5px]">
                    <span class="shrink-0 text-body-muted">{{ __('media.picker_detail_uploader') }}</span>
                    <span class="truncate text-body-text">{{ $mp['detailUploader'] }}</span>
                </div>
            @endif
        </div>

        {{-- "Used in": every post/product using this image, grouped by role (cover / gallery / description /
             content). One heading carries the count; rows name the place and its code or address and are
             not links (the picker is for choosing a file). Empty = safe to delete. An entry using
             this media in two roles appears under each. The website's own pictures (logo, favicon, share
             image) are listed last, so the count always matches the rows and such a file never reads as
             safe to delete. --}}
        @php($usages = $mp['detailUsages'] ?? [])
        @php($kindIcons = ['product' => 'ri-shopping-bag-3', 'post' => 'ri-article', 'page' => 'ri-file-text'])
        @php($roleIcons = ['cover' => 'ri-image', 'gallery' => 'ri-shopping-bag-3', 'description' => 'ri-file-text', 'content' => 'ri-file-text', 'brand' => 'ri-image'])
        <div>
            <p class="mb-1.5 text-caption font-semibold text-text-muted">{{ $usages === [] ? __('media.picker_detail_used_in') : __('media.picker_detail_used_count', ['count' => \Illuminate\Support\Number::format(count($usages) + array_sum($mp['detailMore'] ?? []), locale: app()->getLocale())]) }}</p>
            @if ($usages === [])
                <p class="m-0 rounded-lg bg-surface-hover px-3 py-2 text-caption text-text-muted">{{ __('media.picker_detail_unused') }}</p>
            @else
                <div class="flex flex-col gap-2">
                    @foreach (['cover', 'gallery', 'description', 'content', 'brand'] as $role)
                        @php($group = array_values(array_filter($usages, fn ($u) => $u['role'] === $role)))
                        @if ($group !== [])
                            <div class="flex flex-col gap-1" wire:key="picker-use-{{ $role }}">
                                <span class="text-caption font-semibold text-text-muted">{{ $role === 'brand' ? __('media.drw.g_brand') : __('media.picker_role_'.$role) }}</span>
                                <ul role="list" class="m-0 flex list-none flex-col gap-1 p-0">
                                    @foreach ($group as $u)
                                        <li class="flex min-h-control-row w-full flex-wrap items-start gap-2 rounded border border-border bg-surface px-2 py-1.5 text-body text-text-strong">
                                            <x-bs-admin::icon :name="$kindIcons[$u['kind']] ?? $roleIcons[$role]" class="mt-0.5 size-4 shrink-0" />
                                            <span class="min-w-0 grow basis-32 [overflow-wrap:anywhere]">{{ $u['label'] }}</span>
                                            @if (($u['sub'] ?? null) !== null)<span class="max-w-full text-caption leading-[1.6] text-text-muted [overflow-wrap:anywhere]">{{ $u['sub'] }}</span>@endif
                                        </li>
                                    @endforeach
                                </ul>
                                @if (($mp['detailMore'][$role] ?? 0) > 0)
                                    <p class="m-0 px-2 text-caption text-text-muted">{{ trans_choice(in_array($role, ['gallery', 'description'], true) ? 'media.more_products' : 'media.more_places', $mp['detailMore'][$role], ['n' => \Illuminate\Support\Number::format($mp['detailMore'][$role], locale: app()->getLocale())]) }}</p>
                                @endif
                            </div>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>

        <div>
            <label for="picker-detail-alt" class="mb-1.5 block text-[11px] font-semibold uppercase tracking-[.03em] text-body-muted">{{ __('media.picker_detail_alt_label') }}</label>
            @can('media.upload')
                <textarea id="picker-detail-alt" wire:model="pickerDetailAlt" rows="3"
                          placeholder="{{ __('media.picker_detail_alt_placeholder') }}"
                          class="block min-h-[64px] w-full resize-y rounded-lg border border-border-strong bg-surface px-[11px] py-[9px] text-[12.5px] text-body-text placeholder:text-placeholder focus:border-accent"></textarea>
                @error('pickerDetailAlt') <p class="mt-1 text-[11px] text-admin-danger-text">{{ $message }}</p> @enderror
                {{-- Compact action row: a saved-tick on the left, a small filled button on the right
                     (a full-width outline button read heavy for a metadata save). --}}
                <div class="mt-2 flex items-center justify-between gap-2">
                    <span class="flex items-center gap-1 text-[11.5px] text-admin-success-text" @if (! session('media-status')) hidden @endif>
                        <x-bs-admin::icon name="ri-checkbox-circle" class="size-3.5" />{{ __('media.picker_detail_saved') }}
                    </span>
                    <button type="button" wire:click="savePickerDetailAlt"
                            class="ml-auto inline-flex items-center gap-1.5 rounded-lg bg-admin-primary px-3.5 py-2 text-[12.5px] font-semibold text-white transition-colors hover:bg-admin-primary/90">
                        <x-bs-admin::icon name="ri-save" class="size-3.5" />{{ __('media.picker_detail_save') }}
                    </button>
                </div>
            @else
                <p class="rounded-lg bg-surface-hover px-3 py-2 text-[12.5px] text-body-muted">{{ $pickerDetailAlt !== '' ? $pickerDetailAlt : '—' }}</p>
            @endcan
        </div>
    </div>
</div>
