{{-- Where the list beside the home slider comes from (board 27): three choices, each saying what it does, and under
     them the way to the screen that keeps the chosen list (SliderListPicker::screen), in a new tab so nothing
     unsaved is lost. A block saved without the key shows «Không hiện» chosen, as the page draws it, and is not
     written. Takes $i, $block and $idp from block-form. --}}
@php
    $ssProps = is_array($block['props'] ?? null) ? $block['props'] : [];
    $ssNow = \App\Modules\Admin\Support\Builder\SliderListPicker::from($ssProps);
    $ssUnsaved = ! isset($ssProps['cat_from']);
    $ssId = ($idp ?? '').'ss-'.$i;
    $ssScreen = app(\App\Modules\Admin\Support\Builder\SliderListPicker::class)->screen($ssNow);
@endphp
<fieldset class="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0" wire:key="ss-{{ $i }}">
    <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('cat_from') }}</legend>
    @foreach (\App\Modules\Theme\Components\SectionProps::SLIDER_LISTS as $ssOption)
        @php $ssImplied = $ssUnsaved && $ssOption === 'none'; @endphp
        <label class="flex min-h-control min-w-0 any-pointer-coarse:min-h-hit cursor-pointer items-center gap-2.5 rounded-md border border-border-input bg-surface px-3 py-1.5 has-checked:border-primary-text has-checked:bg-surface-muted has-focus-visible:outline-2 has-focus-visible:outline-primary-text" wire:key="{{ $ssId }}-{{ $ssOption }}{{ $ssImplied ? '-implied' : '' }}">
            <input type="radio" name="{{ $ssId }}" value="{{ $ssOption }}" @if ($ssImplied) checked @else wire:model.live="blocks.{{ $i }}.props.cat_from" @endif class="tick-box">
            <span class="flex min-w-0 flex-col [overflow-wrap:anywhere]">
                <span class="text-body font-semibold text-text-strong">{{ __('entries.opt_cat_from_'.$ssOption) }}</span>
                <span class="text-caption text-text-muted">{{ __('entries.opt_cat_from_hint_'.$ssOption) }}</span>
            </span>
        </label>
    @endforeach
    @if ($ssScreen !== null)
        <a class="inline-flex min-h-control items-center gap-1.5 self-start any-pointer-coarse:min-h-hit text-body font-medium text-primary-text underline" href="{{ $ssScreen['url'] }}" target="_blank" rel="noopener">{{ $ssScreen['label'] }}<x-bs-admin::icon name="ri-external-link" class="size-4" /></a>
    @endif
</fieldset>
