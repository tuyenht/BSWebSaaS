{{-- The run of the AI on «Mẫu thư», drawn where the running template's editor is not open: how far it is, with «Dừng»
     (the root's x-data). $place: 'list' beside the button, 'top' above an open mail. All of it is written by the
     browser, so a redraw leaves it alone. $sm and $gbtn: the view's icon size and quiet button. --}}
<div wire:ignore wire:key="mt-ai-run-{{ $place }}" class="contents">
    <div x-show="aiBusy && ! aiHere()" x-cloak data-mt-ai-run class="flex min-w-0 flex-wrap items-center gap-[9px]">
        <span class="inline-flex min-h-[34px] max-w-full min-w-0 items-center gap-2 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-primary-text" aria-hidden="true">
            <span class="size-3.5 shrink-0 animate-spin rounded-full border-2 border-primary-text/25 border-t-primary-text motion-reduce:animate-none"></span>
            <span class="min-w-0" x-text="aiRunText()"></span>
        </span>
        @include('admin::livewire.partials.mail-ai-stop', ['mark' => 'data-mt-ai-stop'])
    </div>
</div>
