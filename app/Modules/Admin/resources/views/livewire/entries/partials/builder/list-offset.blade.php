{{-- «Bỏ qua mấy bài đầu» of an article grid, «Bỏ qua mấy sản phẩm đầu» of a product grid (board 27): a − / + stepper. Takes $i, $block and $idp from block-form. --}}
@php
    $loNow = \App\Modules\Theme\Components\SectionProps::listOffset(is_array($block['props'] ?? null) ? $block['props'] : []);
    $loOf = $block['type'] === 'product_grid' ? '_products' : '';
    $loSaid = $loNow === 0 ? __('entries.pb.offset_none') : __('entries.pb.offset_n'.$loOf, ['n' => $loNow]);
    $loId = ($idp ?? '').'lo-'.$i;
    $loBtn = 'inline-flex size-11 shrink-0 items-center justify-center rounded border border-border bg-surface text-text hover:bg-surface-muted disabled:opacity-40';
@endphp
<div class="flex min-w-0 flex-col gap-1.5" role="group" aria-labelledby="{{ $loId }}-label" aria-describedby="{{ $loId }}-hint" wire:key="lo-{{ $i }}">
    <span class="text-body font-medium text-text" id="{{ $loId }}-label">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('offset', $block['type']) }}</span>
    <div class="flex items-center gap-2">
        <button type="button" class="{{ $loBtn }}" id="{{ $loId }}-less" wire:click="stepListOffset({{ \Illuminate\Support\Js::from($i) }}, -1)" aria-label="{{ __('entries.pb.offset_less') }}" @disabled($loNow <= 0)><x-bs-admin::icon name="ri-subtract" class="size-4" /></button>
        <span class="min-w-0 flex-1 text-center text-body text-text-strong" aria-hidden="true">{{ $loSaid }}</span>
        <button type="button" class="{{ $loBtn }}" id="{{ $loId }}-more" wire:click="stepListOffset({{ \Illuminate\Support\Js::from($i) }}, 1)" aria-label="{{ __('entries.pb.offset_more') }}" @disabled($loNow >= \App\Modules\Theme\Components\SectionProps::LIST_OFFSET_MAX)><x-bs-admin::icon name="ri-add" class="size-4" /></button>
    </div>
    <p id="{{ $loId }}-hint" class="m-0 text-caption text-text-muted">{{ __('entries.pb.offset_hint'.$loOf) }}</p>
    <x-bs-admin::sr-live>{{ $loSaid }}</x-bs-admin::sr-live>
    @error('blocks.'.$i.'.props.offset')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
</div>
