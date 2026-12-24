{{-- board .km-seg: one choice of a few, joined; native radios, so the arrow keys and the form names work --}}
<div class="inline-flex max-w-full flex-wrap overflow-hidden rounded border border-border-input" role="radiogroup" aria-label="{{ $label }}">
    @foreach ($options as $value => $words)
        <label class="inline-flex min-h-control cursor-pointer items-center px-3.5 text-body text-text not-first:border-s not-first:border-border-input any-pointer-coarse:min-h-hit has-checked:bg-admin-primary has-checked:text-white has-focus-visible:outline-2 has-focus-visible:-outline-offset-2 has-focus-visible:outline-focus">
            <input type="radio" class="sr-only" name="{{ $name }}" value="{{ $value }}" wire:model.live="{{ $model }}">{{ $words }}
        </label>
    @endforeach
</div>
