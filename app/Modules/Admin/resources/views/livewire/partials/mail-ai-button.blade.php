{{-- An AI button of «Mẫu thư» ($ai: Concerns\TranslatesMailTemplates; $run: what a press runs on the page's root). Off, it
     stays focusable and says why when pressed; while a run goes on it turns and does nothing. --}}
<x-bs-admin::button type="button" variant="soft" color="primary" size="sm" data-mt-ai
    title="{{ $ai['tip'] }}" aria-describedby="mt-ai-tip" aria-disabled="{{ $ai['blocked'] ? 'true' : 'false' }}"
    x-bind:aria-busy="aiBusy ? 'true' : 'false'"
    x-on:click="{{ $ai['blocked'] ? 'aiToast('.\Illuminate\Support\Js::from($ai['tip']).', true)' : $run }}">
    <x-bs-admin::icon name="ri-sparkling-2" class="{{ $sm }}" x-show="! aiBusy" />
    <x-bs-admin::icon name="ri-loader-4" class="{{ $sm }} animate-spin motion-reduce:animate-none" x-show="aiBusy" x-cloak />
    <span x-text="aiBusy ? {{ \Illuminate\Support\Js::from(__('entries.ai.busy')) }} : {{ \Illuminate\Support\Js::from($ai['label']) }}">{{ $ai['label'] }}</span>
</x-bs-admin::button>
<span id="mt-ai-tip" class="sr-only">{{ $ai['tip'] }} {{ __('admin.mt_ai_privacy') }}</span>
