{{-- «Dịch» beside the languages of an editor that keeps every language in one form until «Lưu» (boards 10 and 12; the Alpine
     methods of resources/js/admin-ai-fill.js, the state of Livewire\Concerns\FillsFormWithAi::aiFormBar as $bar). Placed
     in the editor's wrapping row of languages. $id is the prefix of its element ids, $label the button's words before the
     part starts, $lockNote what the plan is missing. A button that is off stays reachable and says why when pressed. --}}
@php $glyph = 'size-[min(1.5rem,calc(0.875rem+var(--user-text-boost)))] shrink-0'; @endphp
@if ($bar['locked'])
    <x-bs-admin::button variant="outline" color="secondary" size="sm" class="ms-auto" data-ai-locked aria-disabled="true"
                        title="{{ __('catalog.ai.lock_aria') }}" aria-describedby="{{ $id }}-lock" x-on:click="aiLocked()">
        <x-bs-admin::icon name="ri-lock-2" :class="$glyph" />{{ __('catalog.ai.short') }}
    </x-bs-admin::button>
    <div id="{{ $id }}-lock" role="note" class="flex basis-full flex-wrap items-center gap-2 rounded-md border border-border bg-surface-muted px-3 py-2 text-small leading-normal text-text">
        <x-bs-admin::icon name="ri-translate-2" :class="$glyph.' text-text-muted'" />
        <span class="min-w-0 flex-[1_1_12.5rem]">{{ $lockNote }}</span>
        <x-bs-admin::plan-lock icon="ri-vip-crown" :offer="$bar['offer']" :ask="__('admin.pu.ask_billing')" />
    </div>
@else
    <div class="ms-auto flex max-w-full flex-wrap items-center justify-end gap-2">
        @if ($bar['on'])
            <x-bs-admin::badge color="warning" soft data-ai-quota x-bind:title="aiQuotaTip()">
                <x-bs-admin::icon name="ri-sparkling-2" class="size-3.5 shrink-0" /><span x-text="aiQuota()">{{ __('entries.ai.quota', ['left' => number_format($bar['left'], 0, ',', '.')]) }}</span>
            </x-bs-admin::badge>
        @endif
        <x-bs-admin::button variant="soft" color="primary" size="sm" data-ai-translate aria-describedby="{{ $id }}-why {{ $id }}-privacy"
                            x-bind:aria-disabled="aiBusy || aiWhy() !== '' ? 'true' : null" x-bind:aria-busy="aiBusy ? 'true' : null" x-bind:title="aiTip()"
                            x-on:click="aiRun()">
            <x-bs-admin::icon name="ri-sparkling-2" :class="$glyph" x-show="! aiBusy" />
            <x-bs-admin::icon name="ri-loader-4" :class="$glyph.' animate-spin motion-reduce:animate-none'" x-show="aiBusy" x-cloak />
            <span x-text="aiBusy ? @js(__('entries.ai.busy')) : aiLabel()">{{ $label }}</span>
        </x-bs-admin::button>
        <span id="{{ $id }}-why" class="sr-only" x-text="aiTip()"></span>
        <span id="{{ $id }}-privacy" class="sr-only">{{ __('entries.ai.privacy') }}</span>
        <span role="status" class="sr-only" x-text="aiBusy ? @js(__('entries.ai.busy')) : ''"></span>
    </div>
@endif
