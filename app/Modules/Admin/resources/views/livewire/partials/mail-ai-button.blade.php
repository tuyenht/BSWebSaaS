{{-- An AI button of «Mẫu thư» ($ai: Concerns\TranslatesMailTemplates; $run: what a press runs on the page's root; $sm: the
     view's icon size). Off, it stays focusable, the reason stands under it, and a press says it again and sends nothing.
     It is not drawn while a run goes on (partials/mail-ai-run). The wrapper adds no box, so all of it wraps in the row it
     stands in. --}}
<div class="contents" data-mt-ai-box>
    <x-bs-admin::button type="button" variant="soft" color="primary" size="sm" data-mt-ai x-show="! aiBusy"
        title="{{ $ai['tip'] }}" aria-describedby="mt-ai-tip mt-ai-pv" aria-disabled="{{ $ai['blocked'] ? 'true' : 'false' }}"
        x-on:click="{{ $ai['blocked'] ? 'aiToast('.\Illuminate\Support\Js::from($ai['tip']).', true)' : $run }}">
        <x-bs-admin::icon name="ri-sparkling-2" class="{{ $sm }}" />{{ $ai['label'] }}
    </x-bs-admin::button>
    <span id="mt-ai-pv" class="sr-only">{{ __('admin.mt_ai_privacy') }}</span>
    @if ($ai['reason'] === null)
        <span id="mt-ai-tip" class="sr-only">{{ $ai['tip'] }}</span>
    @else
        <span id="mt-ai-tip" x-show="! aiBusy" class="min-w-0 flex-[1_1_100%] text-[calc(0.75rem+var(--user-text-boost))] leading-normal text-text-muted">{{ $ai['reason'] }}</span>
    @endif
</div>
