{{-- What the AI run of «Mẫu thư» has to tell (aiRes): the templates it could not save by name, each with its reason, one a
     stop left in part, or the connection lost on the way. It stays until closed. $place: 'list' under the toolbar,
     'top' above an open mail; $class places it. $xs: the view's icon size. --}}
<div wire:ignore wire:key="mt-ai-result-{{ $place }}" class="contents">
    @foreach (['warn' => ['warning', 'ri-error-warning'], 'err' => ['danger', 'ri-wifi-off']] as $kind => [$color, $icon])
        <x-bs-admin::alert :color="$color" :icon="$icon" :class="$class" role="status" data-mt-ai-result="{{ $kind }}" x-show="aiRes?.kind === '{{ $kind }}'" x-cloak>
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
