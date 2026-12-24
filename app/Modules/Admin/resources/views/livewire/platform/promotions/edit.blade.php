@php
    use App\Modules\Admin\Livewire\Platform\Promotions\Edit;
    use App\Modules\Admin\Support\Promotions\PromotionText;
    use App\Modules\Billing\Support\PromotionDesk;

    // board «Chương trình và mã khuyến mại» 2a–2c, 4a, 4b, 10–12
    $glyph = 'size-[1.15em] shrink-0';
    $label = 'text-body font-semibold text-text';
    $hint = 'm-0 text-caption text-text-muted';
    $input = 'w-full min-w-0 rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder aria-invalid:border-danger-text';
    $isNew = $ulid === null;
    $reasons = PromotionText::reasons($need);
    $kinds = ['percent' => __('admin.promo_kind_percent'), 'amount' => __('admin.promo_kind_amount')];
    $fields = [
        ['name', 'name', 'name', true, 'text', 120, '', null, null],
        ['code', 'code', 'code', true, 'text', 40, 'font-mono uppercase', __('admin.promo_code_hint'), null],
        ['starts', 'startsOn', 'starts', true, 'date', null, '', null, null],
        ['ends', 'endsOn', 'ends', false, 'date', null, '', __('admin.promo_ends_hint'), null],
        ['max', 'maxUses', 'max', false, 'text', 20, '', __('admin.promo_max_hint'), __('admin.promo_unit_uses')],
        ['budget', 'budget', 'budget', false, 'text', 30, '', __('admin.promo_budget_hint'), '₫'],
    ];
@endphp
<div class="flex flex-col gap-4" x-data x-on:promo-focus.window="$nextTick(() => requestAnimationFrame(() => document.getElementById($event.detail.id)?.focus()))">
    @if (! $may)
        <x-bs-admin::alert color="warning" icon="ri-lock" role="note">{{ __('admin.promo_noperm') }}</x-bs-admin::alert>
    @else
        <x-bs-admin::screen-head :title="$isNew ? __('admin.promo_create') : __('admin.promo_edit_title', ['name' => $savedName])" :guide="false"
            :crumb="[['label' => __('admin.platform_promotions'), 'url' => route('platform.promotions.index')], ['label' => $isNew ? __('admin.promo_create') : $savedName]]">
            @unless ($isNew)
                <x-bs-admin::badge :soft="true" :color="PromotionText::tone($state)">{{ PromotionText::state($state) }}</x-bs-admin::badge>
            @endunless
        </x-bs-admin::screen-head>

        <section class="flex min-w-0 flex-col gap-4 rounded-md border border-border bg-surface p-4 shadow-card">
            <div class="grid gap-4 min-[720px]:grid-cols-2">
                @foreach ($fields as [$key, $property, $words, $required, $type, $length, $extra, $help, $unit])
                    <div class="flex min-w-0 flex-col gap-1.5">
                        <label for="km-{{ $key }}" class="{{ $label }}">{{ __('admin.promo_f_'.$words) }}@if ($required) <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">({{ __('admin.plans_required') }})</span>@endif</label>
                        <span class="flex items-center gap-2">
                            <input id="km-{{ $key }}" type="{{ $type }}" class="field {{ $input }} {{ $extra }}" @if ($length !== null) maxlength="{{ $length }}" @endif @if ($unit !== null) inputmode="numeric" @endif
                                autocomplete="off" @if ($key === 'budget') wire:model.live.debounce.400ms="{{ $property }}" @else wire:model.live.blur="{{ $property }}" @endif
                                aria-invalid="{{ isset($refused[$key]) ? 'true' : 'false' }}" aria-describedby="{{ isset($refused[$key]) ? 'km-'.$key.'-e' : '' }}{{ $help !== null ? ' km-'.$key.'-h' : '' }}">
                            @if ($unit !== null)<span class="shrink-0 text-body text-text-muted">{{ $unit }}</span>@endif
                        </span>
                        @isset($refused[$key])
                            <x-bs-admin::field-error id="km-{{ $key }}-e">{{ $refused[$key] }}</x-bs-admin::field-error>
                        @endisset
                        @if ($help !== null)<p id="km-{{ $key }}-h" class="{{ $hint }}">{{ $help }}</p>@endif
                    </div>
                @endforeach

                <div class="flex min-w-0 flex-col items-start gap-1.5">
                    <span class="{{ $label }}">{{ __('admin.promo_f_audience') }}</span>
                    @include('admin::livewire.platform.promotions.partials.segment', ['name' => 'km-audience', 'model' => 'audience', 'label' => __('admin.promo_f_audience'),
                        'options' => [PromotionDesk::EVERYONE => __('admin.promo_everyone'), PromotionDesk::ACCOUNTS => __('admin.promo_accounts')]])
                    @if ($audience === PromotionDesk::ACCOUNTS)<p class="{{ $hint }}">{{ __('admin.promo_accounts_hint') }}</p>@endif
                </div>
                <div class="flex min-w-0 flex-col gap-1.5">
                    <label for="km-per" class="{{ $label }}">{{ __('admin.promo_f_per') }}</label>
                    <span class="flex items-center gap-2">
                        <input id="km-per" type="text" inputmode="numeric" maxlength="20" autocomplete="off" class="field {{ $input }}" wire:model.live.blur="perAccount"
                            aria-invalid="{{ isset($refused['per']) ? 'true' : 'false' }}" aria-describedby="{{ isset($refused['per']) ? 'km-per-e ' : '' }}km-per-h">
                        <span class="shrink-0 text-body text-text-muted">{{ __('admin.promo_unit_times') }}</span>
                    </span>
                    @isset($refused['per'])
                        <x-bs-admin::field-error id="km-per-e">{{ $refused['per'] }}</x-bs-admin::field-error>
                    @endisset
                    <p id="km-per-h" class="{{ $hint }}">{{ __('admin.promo_per_hint') }}</p>
                </div>
            </div>

            <div class="@container/of flex flex-col gap-2">
                <h2 class="m-0 {{ $label }}">{{ __('admin.promo_offers') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">({{ __('admin.plans_required') }})</span></h2>
                <div class="hidden gap-3 border-b border-border py-2 text-caption font-semibold text-text-muted @min-[44rem]/of:grid @min-[44rem]/of:grid-cols-[minmax(0,1fr)_13rem_12rem_3rem]" aria-hidden="true">
                    <span>{{ __('admin.promo_col_item') }}</span><span>{{ __('admin.promo_col_kind') }}</span><span>{{ __('admin.promo_col_off') }}</span><span></span>
                </div>
                @foreach ($benefits as $at => $benefit)
                    @php $bad = $refused['benefit.'.$at] ?? null; @endphp
                    <div wire:key="km-b-{{ $at }}" role="group" aria-label="{{ __('admin.promo_offer_n', ['n' => $at + 1]) }}"
                         class="grid gap-2 rounded-md border border-border p-3.5 @min-[44rem]/of:grid-cols-[minmax(0,1fr)_13rem_12rem_3rem] @min-[44rem]/of:gap-3 @min-[44rem]/of:rounded-none @min-[44rem]/of:border-x-0 @min-[44rem]/of:border-t-0 @min-[44rem]/of:px-0 @min-[44rem]/of:py-3">
                        <div class="flex min-w-0 flex-col gap-1.5">
                            <label for="km-b{{ $at }}-i" class="{{ $label }} @min-[44rem]/of:sr-only">{{ __('admin.promo_col_item') }}</label>
                            <select id="km-b{{ $at }}-i" class="field {{ $input }}" wire:model.live="benefits.{{ $at }}.item" aria-invalid="{{ $bad !== null ? 'true' : 'false' }}" @if ($bad !== null) aria-describedby="km-b{{ $at }}-e" @endif>
                                <option value="{{ Edit::EVERY_PLAN }}">{{ __('admin.promo_every_plan') }}</option>
                                @foreach ($choices as $item)
                                    <option value="{{ $item['code'] }}">{{ PromotionText::item($item) }}</option>
                                @endforeach
                            </select>
                            @if ($bad !== null)
                                <x-bs-admin::field-error id="km-b{{ $at }}-e">{{ $bad }}</x-bs-admin::field-error>
                            @endif
                        </div>
                        <div>
                            @include('admin::livewire.platform.promotions.partials.segment', ['name' => 'km-b'.$at.'-k', 'model' => 'benefits.'.$at.'.kind', 'label' => __('admin.promo_col_kind'), 'options' => $kinds])
                        </div>
                        <span class="flex items-center gap-2 self-start">
                            <input type="text" inputmode="decimal" maxlength="30" autocomplete="off" class="field {{ $input }}" aria-label="{{ __('admin.promo_col_off') }}"
                                wire:model.live.debounce.400ms="benefits.{{ $at }}.value" aria-invalid="{{ $bad !== null ? 'true' : 'false' }}" @if ($bad !== null) aria-describedby="km-b{{ $at }}-e" @endif>
                            <span class="shrink-0 text-body text-text-muted">{{ $benefit['kind'] === 'amount' ? '₫' : '%' }}</span>
                        </span>
                        <div>
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="removeBenefit({{ $at }})" aria-label="{{ __('admin.promo_remove_offer_n', ['n' => $at + 1]) }}">
                                <x-bs-admin::icon name="ri-delete-bin" :class="$glyph" /><span class="@min-[44rem]/of:hidden">{{ __('admin.promo_remove_offer') }}</span>
                            </x-bs-admin::button>
                        </div>
                    </div>
                @endforeach
                <div>
                    <x-bs-admin::button variant="outline" color="secondary" id="km-add-offer" wire:click="addBenefit"><x-bs-admin::icon name="ri-add" :class="$glyph" /><span>{{ __('admin.promo_add_offer') }}</span></x-bs-admin::button>
                </div>
                @isset($refused['benefits'])
                    <x-bs-admin::field-error>{{ $refused['benefits'] }}</x-bs-admin::field-error>
                @endisset
                <p class="{{ $hint }}">{{ __('admin.promo_offers_hint') }}</p>
                <p class="{{ $hint }}">{{ __('admin.promo_first_period') }}</p>
            </div>

            @if ($audience === PromotionDesk::ACCOUNTS)
                @include('admin::livewire.platform.promotions.partials.customers', ['rows' => $list, 'adds' => true, 'removes' => true, 'limit' => \App\Modules\Admin\Support\Pricing\MoneyInput::parse($perAccount) ?? 1])
            @endif

            @if ($need->approval)
                <x-bs-admin::alert color="warning" icon="ri-shield-user" role="status">{{ $reasons === '' ? __('admin.promo_needs') : __('admin.promo_needs_why', ['why' => $reasons]) }}</x-bs-admin::alert>
            @endif
            @isset($refused['page'])
                <x-bs-admin::alert color="danger">{{ $refused['page'] }}</x-bs-admin::alert>
            @endisset

            <div class="flex flex-wrap justify-end gap-2">
                <x-bs-admin::button variant="outline" color="secondary" :href="route('platform.promotions.index')">{{ __('admin.cancel') }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="secondary" wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft,submit">{{ __('admin.promo_save_draft') }}</x-bs-admin::button>
                <x-bs-admin::button color="primary" wire:click="submit" wire:loading.attr="disabled" wire:target="saveDraft,submit">
                    <x-bs-admin::icon :name="$need->approval ? 'ri-send-plane' : 'ri-check'" :class="$glyph" /><span>{{ $need->approval ? __('admin.promo_send') : __('admin.promo_save_run') }}</span>
                </x-bs-admin::button>
            </div>
        </section>

        <x-bs-admin::unsaved-dialog :count="$changes" save="saveQuietly" discard="resetChanges"
            :body="__('admin.unsaved.body_leave', ['label' => trim($name) !== '' ? trim($name) : ($isNew ? __('admin.promo_create') : $savedName)])" />
    @endif
</div>
