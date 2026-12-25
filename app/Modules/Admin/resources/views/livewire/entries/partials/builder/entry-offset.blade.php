{{-- «Bỏ qua mấy bài đầu» (board 27): a − / + stepper. Takes $i, $block and $idp from block-form. --}}
@php
    $eoNow = \App\Modules\Cms\Components\EntryGridComponent::offset(is_array($block['props'] ?? null) ? $block['props'] : []);
    $eoSaid = $eoNow === 0 ? __('entries.pb.offset_none') : __('entries.pb.offset_n', ['n' => $eoNow]);
    $eoId = ($idp ?? '').'eo-'.$i;
    $eoBtn = 'inline-flex size-11 shrink-0 items-center justify-center rounded border border-border bg-surface text-text hover:bg-surface-muted disabled:opacity-40';
@endphp
<div class="flex min-w-0 flex-col gap-1.5" role="group" aria-labelledby="{{ $eoId }}-label" aria-describedby="{{ $eoId }}-hint" wire:key="eo-{{ $i }}">
    <span class="text-body font-medium text-text" id="{{ $eoId }}-label">{{ __('entries.prop.offset') }}</span>
    <div class="flex items-center gap-2">
        <button type="button" class="{{ $eoBtn }}" id="{{ $eoId }}-less" wire:click="stepEntryOffset({{ \Illuminate\Support\Js::from($i) }}, -1)" aria-label="{{ __('entries.pb.offset_less') }}" @disabled($eoNow <= 0)><x-bs-admin::icon name="ri-subtract" class="size-4" /></button>
        <span class="min-w-0 flex-1 text-center text-body text-text-strong" aria-hidden="true">{{ $eoSaid }}</span>
        <button type="button" class="{{ $eoBtn }}" id="{{ $eoId }}-more" wire:click="stepEntryOffset({{ \Illuminate\Support\Js::from($i) }}, 1)" aria-label="{{ __('entries.pb.offset_more') }}" @disabled($eoNow >= \App\Modules\Theme\Components\SectionProps::ENTRY_OFFSET_MAX)><x-bs-admin::icon name="ri-add" class="size-4" /></button>
    </div>
    <p id="{{ $eoId }}-hint" class="m-0 text-caption text-text-muted">{{ __('entries.pb.offset_hint') }}</p>
    <x-bs-admin::sr-live>{{ $eoSaid }}</x-bs-admin::sr-live>
    @error('blocks.'.$i.'.props.offset')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
</div>
