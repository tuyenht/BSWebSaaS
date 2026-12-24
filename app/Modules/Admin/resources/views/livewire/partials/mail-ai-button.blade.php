{{-- An AI button of «Mẫu thư» ($ai: Concerns\TranslatesMailTemplates; $run: what a press runs on the page's root; $sm and
     $gbtn: the view's icon size and quiet button). Off, it stays focusable, the reason stands under it, and a press says it
     again and sends nothing. While a run goes on, how far it is and «Dừng» take its place; the wrapper adds no box, so all of
     it wraps in the row it stands in. --}}
<div class="contents" data-mt-ai-box>
    <x-bs-admin::button type="button" variant="soft" color="primary" size="sm" data-mt-ai x-show="! aiBusy"
        title="{{ $ai['tip'] }}" aria-describedby="mt-ai-tip mt-ai-pv" aria-disabled="{{ $ai['blocked'] ? 'true' : 'false' }}"
        x-on:click="{{ $ai['blocked'] ? 'aiToast('.\Illuminate\Support\Js::from($ai['tip']).', true)' : $run }}">
        <x-bs-admin::icon name="ri-sparkling-2" class="{{ $sm }}" />{{ $ai['label'] }}
    </x-bs-admin::button>
    <span id="mt-ai-pv" class="sr-only">{{ __('admin.mt_ai_privacy') }}</span>
    @if ($ai['reason'] === null)
        <span id="mt-ai-tip" class="sr-only">{{ $ai['tip'] }}</span>
    @endif
    {{-- a screen reader hears the line below it; the drawn words are hidden from it, so it is read once --}}
    <x-bs-admin::sr-live x-text="aiBusy ? aiRunText() : ''" />
    <span x-show="aiBusy" x-cloak data-mt-ai-run class="inline-flex min-h-[34px] max-w-full min-w-0 items-center gap-2 text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-primary-text" aria-hidden="true">
        <span class="size-3.5 shrink-0 animate-spin rounded-full border-2 border-primary-text/25 border-t-primary-text motion-reduce:animate-none"></span>
        <span class="min-w-0" x-text="aiRunText()"></span>
    </span>
    <button type="button" x-show="aiBusy" x-cloak data-mt-ai-stop class="{{ $gbtn }} aria-disabled:cursor-not-allowed aria-disabled:border-border-strong aria-disabled:bg-surface-hover aria-disabled:text-text-muted"
            aria-disabled="false" x-bind:aria-disabled="aiStop ? 'true' : 'false'" x-on:click="aiStop = true">
        <x-bs-admin::icon name="ri-stop-circle" class="{{ $sm }}" />{{ __('admin.mt_ai_stop') }}
    </button>
    @if ($ai['reason'] !== null)
        <span id="mt-ai-tip" x-show="! aiBusy" class="min-w-0 flex-[1_1_100%] text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">{{ $ai['reason'] }}</span>
    @endif
</div>
