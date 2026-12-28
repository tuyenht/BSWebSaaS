@php
    use App\Modules\Admin\Livewire\Platform\Promotions\Show;
    use App\Modules\Admin\Support\Promotions\PromotionText;
    use App\Modules\Billing\Support\PromotionDesk;
    use App\Modules\Billing\Support\PromotionNeed;

    // board «Chương trình và mã khuyến mại» 3a, 3b, 5a, 5b, 6a, 6b, 12d, 13, 14
    $glyph = 'size-[1.15em] shrink-0';
    $label = 'text-body font-semibold text-text';
    $area = 'field w-full min-w-0 rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder aria-invalid:border-danger-text';
@endphp
<div class="flex flex-col gap-4" x-data x-on:promo-focus.window="$nextTick(() => requestAnimationFrame(() => document.getElementById($event.detail.id)?.focus()))">
    @if (! $may)
        <x-bs-admin::alert color="warning" icon="ri-lock" role="note">{{ __('admin.promo_noperm') }}</x-bs-admin::alert>
    @else
        @php
            $pending = $row['state'] === PromotionDesk::PENDING;
            $title = $pending ? __('admin.promo_pending_title', ['name' => $row['name']]) : $row['name'];
            $limits = implode(' · ', [
                $row['max_uses'] === null ? __('admin.promo_limit_no_uses') : __('admin.promo_limit_uses', ['n' => PromotionText::number($row['max_uses'])]),
                $row['budget_vnd'] === null ? __('admin.promo_limit_no_budget') : __('admin.promo_limit_budget', ['budget' => PromotionText::money($row['budget_vnd'])]),
            ]);
            // the limits may have changed since it was sent: what no longer holds is said without today's numbers
            $why = $need === null ? '' : implode(' · ', array_filter([$need->approval ? PromotionText::reasons($need) : __('admin.promo_why_then'), $row['over_ceiling'] ? __('admin.promo_why_basis') : '']));
            $off = PromotionText::percent((int) max([0, ...array_map(fn (array $b): int => $b['percent_bp'] ?? 0, $row['benefits'])]));
        @endphp
        <x-bs-admin::screen-head :title="$title" :guide="false"
            :crumb="[['label' => __('admin.platform_promotions'), 'url' => route('platform.promotions.index')], ['label' => $row['name']]]">
            <x-bs-admin::badge :soft="true" :color="PromotionText::tone($row['state'])" class="max-md:flex-none!">{{ PromotionText::state($row['state']) }}</x-bs-admin::badge>
            {{-- whoever is to decide on it is offered the decision: changing the terms would take it from them --}}
            @if (in_array($row['state'], [PromotionDesk::DRAFT, PromotionDesk::REJECTED], true) || ($pending && ! $decides))
                <x-bs-admin::button :variant="$row['state'] === PromotionDesk::REJECTED ? 'solid' : 'outline'" :color="$row['state'] === PromotionDesk::REJECTED ? 'primary' : 'secondary'" :href="route('platform.promotions.edit', ['promotion' => $row['ulid']])">
                    <x-bs-admin::icon name="ri-edit" :class="$glyph" /><span>{{ __('admin.plans_edit') }}</span>
                </x-bs-admin::button>
            @endif
            @if ($row['state'] === PromotionDesk::DRAFT)
                <x-bs-admin::button color="primary" wire:click="submit" wire:loading.attr="disabled" wire:target="submit">{{ $waits ? __('admin.promo_send') : __('admin.promo_save_run') }}</x-bs-admin::button>
            @endif
            @if ($changeable && $forList)
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="$dispatch('promo-focus', { id: '{{ $addsToList ? 'km-customer-search' : 'km-customers-h' }}' })">
                    <x-bs-admin::icon name="ri-group" :class="$glyph" /><span>{{ __('admin.promo_edit_customers') }}</span>
                </x-bs-admin::button>
            @endif
            @if ($changeable)
                <x-bs-admin::button variant="outline" color="secondary" wire:click="$set('stopOpen', true)">
                    <x-bs-admin::icon name="ri-stop-circle" :class="$glyph" /><span>{{ __('admin.promo_stop') }}</span>
                </x-bs-admin::button>
            @endif
        </x-bs-admin::screen-head>

        <section class="flex min-w-0 max-w-180 flex-col gap-3.5 rounded-md border border-border bg-surface p-4 shadow-card">
            @if ($pending && ! $decides)
                <x-bs-admin::alert color="info" icon="ri-shield-user" role="note">@if ($mine !== '')<span class="block">{{ __('billing.promotion.refusal.own_promotion') }}</span>@endif<span class="block">{{ PromotionText::note($row) }}</span></x-bs-admin::alert>
            @elseif (! $pending)
                <x-bs-admin::alert :color="PromotionText::tone($row['state']) === 'secondary' ? 'info' : PromotionText::tone($row['state'])" :icon="$row['state'] === 'used_up' ? 'ri-pause-circle' : 'ri-information'" role="note">{{ PromotionText::note($row) }}</x-bs-admin::alert>
            @endif

            <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-body [&_dd]:m-0 [&_dd]:min-w-0 [&_dd]:[overflow-wrap:anywhere] [&_dt]:text-text-muted">
                <dt>{{ __('admin.promo_f_code') }}</dt><dd class="font-mono">{{ $row['code'] }}</dd>
                <dt>{{ __('admin.promo_col_offer') }}</dt><dd>@foreach (PromotionText::benefits($row['benefits'], $items) as $line)<span class="block">{{ $line }}</span>@endforeach</dd>
                <dt>{{ __('admin.promo_limit') }}</dt><dd>{{ $limits }}</dd>
                <dt>{{ __('admin.promo_f_audience') }}</dt><dd>{{ $forList ? __('admin.promo_accounts') : __('admin.promo_everyone') }}</dd>
                <dt>{{ __('admin.promo_f_per') }}</dt><dd>{{ PromotionText::number($row['per_account_limit']) }} {{ __('admin.promo_unit_times') }}</dd>
                <dt>{{ __('admin.promo_col_period') }}</dt><dd>{{ PromotionText::period($row) }}</dd>
                @unless ($pending)
                    <dt>{{ __('admin.promo_col_uses') }}</dt><dd>{{ PromotionText::uses($row) }}</dd>
                    <dt>{{ __('admin.promo_col_budget') }}</dt><dd>{{ PromotionText::budget($row) }}</dd>
                @endunless
                <dt>{{ __('admin.promo_creator') }}</dt><dd>{{ $row['created_by'] ?? '—' }}@if ($creatorGroup !== '') ({{ $creatorGroup }})@endif @if ($row['created_at'] !== null) · {{ PromotionText::at($row['created_at']) }}@endif</dd>
                @if ($why !== '')<dt>{{ __('admin.promo_why') }}</dt><dd>{{ $why }}</dd>@endif
                @if ($mine !== '')<dt>{{ __('admin.promo_you_are') }}</dt><dd>{{ $mine }}</dd>@endif
                @if (! $pending && $row['legal_basis'] !== null)<dt>{{ __('admin.promo_basis') }}</dt><dd>{{ $row['legal_basis'] }}</dd>@endif
            </dl>

            @if ($decides)
                @if ($row['over_ceiling'])
                    <x-bs-admin::alert color="warning" icon="ri-scales-3" role="note">{{ $need->legalBasis ? __('admin.promo_over_ceiling', ['off' => $off, 'limit' => PromotionText::percent(PromotionNeed::ceilingBp())]) : __('admin.promo_over_ceiling_then', ['off' => $off]) }}</x-bs-admin::alert>
                    <div class="flex flex-col gap-1.5">
                        <label for="km-basis" class="{{ $label }}">{{ __('admin.promo_basis') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">({{ __('admin.plans_required') }})</span></label>
                        <textarea id="km-basis" rows="3" maxlength="{{ Show::BASIS_MAX }}" class="{{ $area }}" wire:model.blur.live.blur="basis" aria-invalid="{{ isset($refused['basis']) ? 'true' : 'false' }}" @isset($refused['basis']) aria-describedby="km-basis-e" @endisset></textarea>
                        @isset($refused['basis'])
                            <x-bs-admin::field-error id="km-basis-e">{{ $refused['basis'] }}</x-bs-admin::field-error>
                        @endisset
                    </div>
                @endif
                <div class="flex flex-col gap-1.5">
                    <label for="km-reason" class="{{ $label }}">{{ __('admin.promo_reason') }}</label>
                    <textarea id="km-reason" rows="2" maxlength="{{ Show::REASON_MAX }}" class="{{ $area }}" placeholder="{{ __('admin.promo_reason_ph') }}" wire:model.blur.live.blur="reason" aria-invalid="{{ isset($refused['reason']) ? 'true' : 'false' }}" aria-describedby="{{ isset($refused['reason']) ? 'km-reason-e ' : '' }}km-reason-h"></textarea>
                    @isset($refused['reason'])
                        <x-bs-admin::field-error id="km-reason-e">{{ $refused['reason'] }}</x-bs-admin::field-error>
                    @endisset
                    <p id="km-reason-h" class="m-0 text-caption text-text-muted">{{ $ended ? __('admin.promo_decide_note_over') : __('admin.promo_decide_note') }}</p>
                </div>
            @endif

            @isset($refused['page'])
                <x-bs-admin::alert color="danger">{{ $refused['page'] }}</x-bs-admin::alert>
            @endisset

            @if ($decides)
                <div class="flex flex-wrap justify-end gap-2">
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="reject" wire:loading.attr="disabled" wire:target="approve,reject">{{ __('admin.promo_reject') }}</x-bs-admin::button>
                    <x-bs-admin::button color="primary" wire:click="approve" wire:loading.attr="disabled" wire:target="approve,reject">
                        <x-bs-admin::icon name="ri-check-double" :class="$glyph" /><span>{{ __('admin.promo_approve') }}</span>
                    </x-bs-admin::button>
                </div>
            @endif
        </section>

        @if ($forList)
            <section class="flex min-w-0 flex-col gap-3 rounded-md border border-border bg-surface p-4 shadow-card">
                @if ($changeable && ! $addsToList)
                    <x-bs-admin::alert color="warning" icon="ri-information" role="note">{{ __('billing.promotion.refusal.list_is_the_limit') }}</x-bs-admin::alert>
                @endif
                @include('admin::livewire.platform.promotions.partials.customers', ['rows' => $list, 'picked' => [], 'adds' => $addsToList, 'removes' => $changeable, 'limit' => $row['per_account_limit']])
            </section>
        @endif

        @if ($hasUses)
            @include('admin::livewire.platform.promotions.partials.uses')
        @endif

        @if ($changeable)
            <x-bs-admin::modal model="stopOpen" size="narrow" :title="__('admin.promo_stop_title', ['name' => $row['name']])" :close-label="__('admin.promo_close')">
                <p class="m-0 text-body text-text">{{ __('admin.promo_stop_text', ['code' => $row['code'] ?? '']) }}</p>
                <x-slot:footer>
                    <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.promo_close') }}</x-bs-admin::button>
                    <x-bs-admin::button color="danger" wire:click="stop" wire:loading.attr="disabled" wire:target="stop">
                        <x-bs-admin::icon name="ri-stop-circle" :class="$glyph" /><span>{{ __('admin.promo_stop') }}</span>
                    </x-bs-admin::button>
                </x-slot:footer>
            </x-bs-admin::modal>
        @endif
    @endif

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" :seq="$toastSeq" dismiss="dismissToast" />
</div>
