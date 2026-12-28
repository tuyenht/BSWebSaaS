{{-- Says on a block's row of the editor that visitors do not get it (board 07): a struck-through eye and words,
     never the colour alone. Takes $text. --}}
<span class="mt-0.5 flex items-start gap-1.5 text-caption font-semibold text-text-strong">
    <x-bs-admin::icon name="ri-eye-off" class="mt-0.5 size-3.5 shrink-0" />
    <span class="min-w-0">{{ $text }}</span>
</span>
