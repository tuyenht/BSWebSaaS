{{-- The run of the AI on «Mẫu thư», once above the list or the open template (the root's x-data): how far it is with
     «Dừng», then what it could not save (aiRes): the templates by name, each with its reason, or the connection lost on
     the way. The result stays until closed. All of it is written by the browser, so a redraw leaves it alone.
     $sm, $xs and $gbtn: the view's icon sizes and quiet button. --}}
<div wire:ignore wire:key="mt-ai-run" class="contents">
    {{-- a screen reader hears this line; the drawn words are hidden from it, so they are read once --}}
    <x-bs-admin::sr-live x-text="aiBusy ? aiRunText() : ''" />
    <div x-show="aiBusy" x-cloak data-mt-ai-run class="flex min-w-0 flex-wrap items-center gap-[9px]">
        <span class="inline-flex min-h-[34px] max-w-full min-w-0 items-center gap-2 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-primary-text" aria-hidden="true">
            <span class="size-3.5 shrink-0 animate-spin rounded-full border-2 border-primary-text/25 border-t-primary-text motion-reduce:animate-none"></span>
            <span class="min-w-0" x-text="aiRunText()"></span>
        </span>
        <button type="button" data-mt-ai-stop class="{{ $gbtn }} aria-disabled:cursor-not-allowed aria-disabled:border-border-strong aria-disabled:bg-surface-hover aria-disabled:text-text-muted"
                aria-disabled="false" x-bind:aria-disabled="aiStop ? 'true' : 'false'" x-on:click="aiStop = true">
            <x-bs-admin::icon name="ri-stop-circle" class="{{ $sm }}" />{{ __('admin.mt_ai_stop') }}
        </button>
    </div>
    @foreach (['warn' => ['warning', 'ri-error-warning'], 'err' => ['danger', 'ri-wifi-off']] as $kind => [$color, $icon])
        <x-bs-admin::alert :color="$color" :icon="$icon" role="status" data-mt-ai-result="{{ $kind }}" x-show="aiRes?.kind === '{{ $kind }}'" x-cloak>
            <div class="flex items-start gap-2.5">
                <div class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                    <b x-show="aiRes?.title" x-text="aiRes?.title"></b>
                    <ul class="m-0 mt-1 list-disc ps-[18px]">
                        <template x-for="(line, n) in aiRes?.lines ?? []" :key="n"><li x-text="line"></li></template>
                    </ul>
                </div>
                <button type="button" class="hit-area -my-1 -me-1 inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded border-0 bg-transparent text-current hover:bg-current/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current"
                        aria-label="{{ __('entries.pb.note_close') }}" title="{{ __('entries.pb.note_close') }}" x-on:click="aiClose()">
                    <x-bs-admin::icon name="ri-close" class="{{ $xs }}" />
                </button>
            </div>
        </x-bs-admin::alert>
    @endforeach
</div>
