@php
    // «Nhật ký sử dụng» (design board c-han-ngach-ai-va-mua-them, state «Nhật ký sử dụng»): the filter by
    // kind of work, what a line is, a line per charge (time, work, words) that wraps on a phone, and the
    // empty states. The board draws no paging: the audit log's «Trước» / «Sau» stand under the lines.
    $glyph = 'size-ic shrink-0';
    $pill = 'hit-area inline-flex min-h-control max-w-full min-w-0 items-center rounded-full border px-3 py-1.5 text-start text-small [overflow-wrap:anywhere] any-pointer-coarse:min-h-hit';
@endphp
<div x-data x-on:pu-focus.window="$nextTick(() => document.getElementById($event.detail.id)?.focus())">
    <x-bs-admin::settings-shell active="quota" card="none" below>
        {{-- one live region, always there: what the list shows after a filter, a page or a retry --}}
        <x-bs-admin::sr-live data-pu-live>{{ $live }}</x-bs-admin::sr-live>
        <section class="flex min-w-0 flex-col rounded-md border border-border bg-surface shadow-card" aria-labelledby="pu-log-h">
            <div class="flex flex-wrap items-center gap-2 border-b border-border px-4 py-3">
                <x-bs-admin::icon name="ri-file-list-3" :class="$glyph.' text-primary-text'" />
                <h2 id="pu-log-h" tabindex="-1" class="m-0 min-w-0 flex-[1_1_9rem] text-body font-semibold text-text-strong">{{ __('admin.pu.log') }}</h2>
                <x-bs-admin::button variant="outline" color="neutral" class="ms-auto" :href="route('admin.settings.plan-usage')" data-pu-back>
                    <x-bs-admin::icon name="ri-arrow-left" :class="$glyph" />
                    <span>{{ __('admin.pu.log_back') }}</span>
                </x-bs-admin::button>
            </div>
            <div role="radiogroup" aria-label="{{ __('admin.pu.log_filter') }}" class="flex flex-wrap gap-2 border-b border-border px-4 py-3"
                 x-data="{ step(el, by) { const r = [...$root.querySelectorAll('[role=radio]')]; r[(r.indexOf(el) + by + r.length) % r.length].focus() } }">
                @foreach (['', ...$kinds] as $kind)
                    <button type="button" role="radio" aria-checked="{{ $picked === $kind ? 'true' : 'false' }}" tabindex="{{ $picked === $kind ? '0' : '-1' }}" data-pu-pick="{{ $kind }}"
                            x-on:keydown.right.prevent="step($el, 1)" x-on:keydown.down.prevent="step($el, 1)" x-on:keydown.left.prevent="step($el, -1)" x-on:keydown.up.prevent="step($el, -1)"
                            wire:click="pick({{ Js::from($kind) }})"
                            @class([$pill, 'border-primary-text bg-primary-soft font-semibold text-primary-text' => $picked === $kind, 'border-border-strong bg-surface font-medium text-text hover:bg-surface-hover' => $picked !== $kind])>{{ $kind === '' ? __('admin.pu.log_all') : __('admin.pu.kind.'.$kind) }}</button>
                @endforeach
            </div>
            <p class="m-0 flex items-start gap-2 border-b border-border bg-surface-muted px-4 py-2.5 text-small text-text-muted">
                <x-bs-admin::icon name="ri-information" :class="$glyph.' mt-px'" />
                <span>{{ __('admin.pu.log_note') }}</span>
            </p>
            @if ($rows === null)
                <div class="p-4">
                    @include('admin::livewire.settings.partials.plan-usage-notice', ['key' => 'failed-log', 'tone' => 'warn', 'icon' => 'ri-error-warning', 'title' => __('admin.pu.fail', ['name' => __('admin.pu.log')]), 'text' => __('admin.pu.fail_again'), 'retry' => 'reload'])
                </div>
            @elseif ($rows === [])
                <x-bs-admin::state-card state="empty" icon="ri-inbox" :title="__('admin.pu.log_empty')" class="border-0! py-7! shadow-none!" data-pu-empty>
                    <p>{{ $picked === '' ? __('admin.pu.log_empty_none') : __('admin.pu.log_empty_filter') }}</p>
                </x-bs-admin::state-card>
            @else
                <ul class="m-0 list-none p-0 transition-opacity" wire:loading.class="opacity-60" wire:loading.attr="aria-busy">
                    @include('admin::livewire.settings.partials.plan-usage-charges', ['charges' => $rows])
                </ul>
            @endif
            @if ($older !== null || $newer !== null)
                <nav class="flex flex-wrap justify-end gap-2 border-t border-border px-4 py-2.5" aria-label="{{ __('admin.audit.pager') }}">
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$newer === null" wire:click="newer({{ Js::from((string) $newer) }})" data-pu-newer>
                        <x-bs-admin::icon name="chevron-left" class="size-4" />{{ __('admin.audit.prev') }}
                    </x-bs-admin::button>
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$older === null" wire:click="older({{ Js::from((string) $older) }})" data-pu-older>
                        {{ __('admin.audit.next') }}<x-bs-admin::icon name="chevron-right" class="size-4" />
                    </x-bs-admin::button>
                </nav>
            @endif
        </section>
    </x-bs-admin::settings-shell>
</div>
