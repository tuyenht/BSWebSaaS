@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    // board «Giá & bán hàng» (c-gia-va-ban-hang): .gb-card / .gb-h2 / .gb-sub / .gb-tag
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]';
    $sub = 'm-0 text-caption text-text-muted [overflow-wrap:anywhere]';
    // a field's look; $input also fills its row, a box with a width of its own takes $inputBox
    $inputBox = 'rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder read-only:bg-surface-muted aria-invalid:border-danger-text';
    $input = 'w-full min-w-0 '.$inputBox;
    $tone = ['ok' => 'success', 'warn' => 'warning', 'bad' => 'danger', 'info' => 'info', '' => 'secondary'];
    $ro = ! $canEdit;
    $locLabel = fn (string $l): string => (string) config('locales.labels.'.$l, strtoupper($l));
    $plans = array_filter($board, fn (array $i): bool => $i['kind'] === 'plan');
    $features = array_filter($board, fn (array $i): bool => $i['kind'] === 'feature');

    // the warn counts on the tabs (board ftBad, pkBad, trMiss)
    $ftBad = count($packErrors['feats'] ?? []);
    $pkBad = count(array_diff_key($packErrors, ['feats' => true]));
    $trMiss = 0;
    foreach ($plans as $code => $p) {
        foreach (PricingBoard::LOCALES as $l) {
            $trMiss += $l !== 'vi' && trim($tr[$l][Index::k($code)]['name'] ?? '') === '' ? 1 : 0;
        }
    }
    $tabs = [
        ['key' => 'feats', 'label' => __('admin.pricing_tab_feats'), 'icon' => 'ri-list-check-3', 'count' => $ftBad ?: null],
        ['key' => 'packs', 'label' => __('admin.pricing_tab_packs'), 'icon' => 'ri-stack', 'count' => $pkBad ?: null],
        ['key' => 'prices', 'label' => __('admin.pricing_tab_prices'), 'icon' => 'ri-calendar-schedule'],
        ['key' => 'addons', 'label' => __('admin.pricing_tab_addons'), 'icon' => 'ri-add-box'],
        ['key' => 'svcs', 'label' => __('admin.pricing_tab_svcs'), 'icon' => 'ri-service'],
        ['key' => 'langs', 'label' => __('admin.pricing_tab_langs'), 'icon' => 'ri-translate-2', 'count' => $trMiss ?: null],
    ];
    $dirtyNames = ['ft' => __('admin.pricing_dirty_ft'), 'pk' => __('admin.pricing_dirty_pk'), 'add' => __('admin.pricing_dirty_add'), 'tr' => __('admin.pricing_dirty_tr')];
@endphp
{{-- gb-focus: a press the server answered took its control away, or turned it off for the wait, and the
     browser dropped the focus on the page; the focus someone has moved since stays (bsFocusBack) --}}
<div class="flex flex-col gap-4" x-data
     x-on:gb-focus.window="if (document.activeElement?.disabled) document.activeElement.blur(); const none = document.createElement('i'); const was = window.bsOpener?.(none); window.bsFocusBack?.(none, () => ($event.detail.keep && was?.isConnected && was !== document.body && ! was.disabled ? was : document.getElementById($event.detail.id)), { preventScroll: true })">
    @if (! $canView)
        <x-bs-admin::state-card state="noperm" icon="ri-lock" :title="__('admin.pricing_noperm_title')">
            <p>{{ __('admin.pricing_noperm_text', ['role' => $group]) }}</p>
        </x-bs-admin::state-card>
    @else
        <x-bs-admin::screen-head :title="__('admin.platform_pricing')" :crumb="[['label' => __('admin.platform_pricing')]]"
            :desc="__('admin.pricing_desc')"
            :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('pricing', __('admin.platform_pricing'))" />

        <x-bs-admin::count-tabs :tabs="$tabs" :active="$tab" action="setTab" :label="__('admin.pricing_tabs_label')" panel="gb-panel" ids="gb-tab" data-guide="tabs" />

        @if ($ro)
            <x-bs-admin::alert color="info" icon="ri-eye" role="note">{{ __('admin.pricing_readonly', ['role' => $group]) }}</x-bs-admin::alert>
        @endif

        {{-- loading: a tab being opened (the board's skeleton) --}}
        <div wire:loading.flex wire:target="setTab,retry" class="{{ $card }} flex-col gap-3 p-4">
            @foreach (['w-[35%]', 'w-[90%]', 'w-[80%]', 'w-[85%]', 'w-[60%]'] as $w)
                <div class="h-3.5 rounded bg-surface-hover {{ $w }}" aria-hidden="true"></div>
            @endforeach
            <x-bs-admin::sr-live>{{ __('admin.pricing_loading') }}</x-bs-admin::sr-live>
        </div>

        @if ($failed)
            {{-- board gb-empty role=alert: a card with the message, left-aligned, and «Thử lại» --}}
            <x-bs-admin::card flush role="alert" data-state="error" class="min-w-0">
                <div class="flex flex-col items-start gap-3 px-4 py-5 text-body text-text-muted">
                    <h2 class="{{ $h2 }}">{{ __('admin.pricing_failed_title') }}</h2>
                    <p class="m-0 max-w-[60ch]">{{ __('admin.pricing_failed_text') }}</p>
                    <x-bs-admin::button color="primary" wire:click="retry" x-on:click="document.getElementById('gb-tab-{{ $tab }}')?.focus()">
                        <x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.pricing_retry') }}
                    </x-bs-admin::button>
                </div>
            </x-bs-admin::card>
        @else
            <div id="gb-panel" role="tabpanel" tabindex="-1" aria-labelledby="gb-tab-{{ $tab }}" class="flex flex-col gap-4" wire:loading.remove wire:target="setTab,retry">
                @include('admin::livewire.platform.pricing.partials.'.$tab)
            </div>

            @php($dirtyText = $dirty === [] ? '' : __('admin.pricing_dirty', ['list' => implode(', ', array_map(fn (string $k): string => $dirtyNames[$k], $dirty))]))
            @if ($dirty !== [])
                {{-- board .gb-sb: a sticky bar at the foot of the page, the sentence first, the buttons at the end --}}
                <div role="region" data-bulk-bar data-toast-clear aria-label="{{ __('admin.pricing_savebar') }}"
                     class="sticky bottom-0 z-20 flex flex-wrap items-center justify-end gap-x-3 gap-y-2 rounded-md border border-border bg-surface px-4 py-3 shadow-[0_-2px_8px_rgb(15_23_41/0.08)]">
                    <span class="min-w-0 flex-[1_1_220px] text-body text-text [overflow-wrap:anywhere]">{{ $dirtyText }}</span>
                    <x-bs-admin::button variant="outline" color="neutral" wire:click="resetChanges">{{ __('admin.pricing_discard') }}</x-bs-admin::button>
                    <x-bs-admin::button color="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save"
                        :aria-disabled="$tried && $packErrors !== [] ? 'true' : null">
                        <x-bs-admin::icon name="ri-save" class="size-4" />{{ __('admin.pricing_save') }}
                    </x-bs-admin::button>
                </div>
            @endif
            {{-- the bar's sentence, announced as it changes (kept outside the bar, so its first words are read too) --}}
            <x-bs-admin::sr-live>{{ $dirtyText }}</x-bs-admin::sr-live>
        @endif

        @if ($canEdit)
            @include('admin::livewire.platform.pricing.partials.dialog')
            @include('admin::livewire.platform.pricing.partials.tiers')
        @endif
    @endif

    {{-- Leaving with prices, packs or add-ons changed and not saved: the shared «Bạn có thay đổi chưa lưu» dialog --}}
    @if ($canEdit)
        <x-bs-admin::unsaved-dialog :count="count($dirty)" :label="__('admin.platform_pricing')" save="save" discard="resetChanges" />
    @endif

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" :seq="$toastSeq" dismiss="dismissToast" />
</div>
