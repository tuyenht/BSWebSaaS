{{-- What a run of the AI could not save («Mẫu thư», the root's aiRes): the templates by name, each with its reason, or the
     connection lost on the way. It stays until closed. All of it is written by the browser, so a redraw leaves it alone.
     $gap: the space around it where it stands; $xs: the view's small icon size. --}}
<div wire:ignore class="contents">
    @foreach (['warn' => ['warning', 'ri-error-warning'], 'err' => ['danger', 'ri-wifi-off']] as $kind => [$color, $icon])
        <x-bs-admin::alert :color="$color" :icon="$icon" role="status" class="{{ $gap }}" data-mt-ai-result="{{ $kind }}" x-show="aiRes?.kind === '{{ $kind }}'" x-cloak>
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
