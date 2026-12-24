{{-- A form block's form (board 27): chosen by name from the website's forms (FormPicker), saved as the
     form's key as before. Takes $i, $block and $idp from block-form. --}}
@php
    $fpLocale = isset($this) && is_string($this->locale ?? null) && $this->locale !== '' ? $this->locale : app(\App\Modules\Tenancy\Context\SiteLocale::class)->default();
    $fpPicker = app(\App\Modules\Admin\Support\Builder\FormPicker::class);
    $fpOptions = $fpPicker->options($fpLocale);
    $fpValue = \App\Modules\Admin\Support\Builder\FormPicker::keyOf($block['props']['form_key'] ?? null);
    $fpGone = $fpOptions !== [] && ! in_array($fpValue, array_column($fpOptions, 'key'), true);
    $fpId = ($idp ?? '').'form-'.$i;
@endphp
<fieldset class="m-0 flex min-w-0 flex-col gap-1.5 border-0 p-0" wire:key="fp-{{ $i }}"@if ($fpGone) aria-describedby="{{ $fpId }}"@endif>
    <legend class="mb-1.5 p-0 text-body font-medium text-text">{{ \App\Modules\Admin\Support\Builder\PropLabel::for('form_key') }}</legend>
    @foreach ($fpOptions as $fpOption)
        <label class="flex min-h-11 min-w-0 cursor-pointer items-center gap-2.5 rounded-md border border-border-input bg-surface px-3 py-1.5 has-checked:border-primary-text has-checked:bg-surface-muted has-focus-visible:outline-2 has-focus-visible:outline-primary-text" wire:key="fp-{{ $i }}-{{ $fpOption['key'] }}">
            <input type="radio" name="{{ $fpId }}-choice" value="{{ $fpOption['key'] }}" wire:model.live="blocks.{{ $i }}.props.form_key" class="shrink-0">
            <span class="flex min-w-0 flex-col [overflow-wrap:anywhere]">
                <span class="text-body font-semibold text-text-strong">{{ $fpOption['name'] }}</span>
                <span class="text-caption text-text-muted">{{ __('entries.pick_form_fields', ['n' => $fpOption['fields']]) }}</span>
            </span>
        </label>
    @endforeach
    @if ($fpOptions === [])
        <p class="m-0 rounded-md border-2 border-dashed border-border-input p-3 text-caption text-text-muted">{{ __('entries.pick_form_empty') }}</p>
    @elseif ($fpGone)
        <p id="{{ $fpId }}" class="m-0 text-caption font-semibold text-danger-text">{{ __('entries.pick_form_gone') }}</p>
    @endif
    @if ($fpPicker->mayManage())
        <a class="inline-flex min-h-11 items-center gap-1.5 self-start text-body font-medium text-primary-text underline" href="{{ route('admin.form-builder.index') }}" target="_blank" rel="noopener">{{ __('entries.pick_form_open') }}<x-bs-admin::icon name="ri-external-link" class="size-4" /></a>
    @endif
</fieldset>
