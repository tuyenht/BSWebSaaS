@php
    use App\Modules\Admin\Livewire\Platform\Sites\Features;
    use App\Modules\Admin\Support\Customers\PlanChangePreview;
    use App\Modules\Admin\Support\Plans\PlanFeatureText;
    use App\Modules\Admin\Support\Sites\SiteFeatureRows;
    use App\Modules\Tenancy\Context\SiteTime;
    use App\Modules\Tenancy\Entitlement\Entitlement;
    use App\Modules\Tenancy\Registry\FeatureRegistry;
    use Carbon\CarbonImmutable;
    use Illuminate\Support\Js;

    $why = 'm-0 flex items-start gap-1.5 text-small text-text-muted';
    $sub = 'text-small text-text-muted [overflow-wrap:anywhere]';
    $customer = $site->tenant;
    $lockToast = static fn (string $why): string => '$dispatch(\'bs-toast\', { text: '.Js::from($why).' })';

    // the dialog (board 04 «Ghi đè “…”»)
    $isSwitch = $editing !== null && $editing['kind'] === 'boolean';
    $editUsed = $editing === null ? null : SiteFeatureRows::usedText($editing);
    $valueBad = $tried && $editing !== null && $typed === null;
    $reasonMissing = $tried && trim($reason) === '';
    // a refusal from the write path, in the dialog's own words where it has them
    $failureText = match ($failure) {
        '' => null,
        'wrong_kind', 'customer_wide', 'bought_only' => __('admin.psites.feat_err_'.$failure),
        'reason_required' => __('admin.psites.feat_dlg_reason_error'),
        'reason_too_long' => __('entries.wf_note_too_long', ['max' => Features::REASON_MAX]),
        default => __('admin.psites.feat_err_unknown_feature'),
    };
    // a website's own value: why, who («Hệ thống» for the platform itself or an account that is gone) and the day
    $siteTime = app(SiteTime::class);
    $noteText = fn (array $note): string => __('admin.psites.feat_own_reason', [
        'reason' => SiteFeatureRows::reasonText($note['reason']),
        'by' => $note['by'] ?? __('admin.customers_history_system'),
        'at' => $note['at'] === '' ? '—' : ($siteTime->forDisplay(CarbonImmutable::parse($note['at']))?->locale(app()->getLocale())->isoFormat('L') ?? '—'),
    ]);
    // lower than what holds now: the warning that nothing already there goes, and the softer save label. A switch
    // whose «on» is the restriction (read-only mode) is never lower when turned off; turned on it has no words of
    // its own yet («Tắt …» would say the opposite), so it shows neither
    $low = $editing !== null && $typed !== null && ($isSwitch
        ? (! FeatureRegistry::restricts($editing['key']) && $editing['value'] === true && $typed === false)
        : (int) $typed < (int) $editing['value']);
    $lowText = null;
    if ($low) {
        $used = (int) ($editing['used'] ?? 0);
        // the limit the typed value gives: the language row adds the languages bought for the website and given to it
        $cap = $isSwitch ? 0 : ($editing['extra'] + $editing['gift'] > 0 ? Entitlement::localeLimitOf((int) $typed, $editing['extra'], $editing['gift']) : (int) $typed);
        $keeps = $used > 0 && ($isSwitch ? $typed === false : $cap < $used);
        $lowText = __($isSwitch ? 'admin.psites.feat_low_switch' : 'admin.psites.feat_low_limit', ['name' => $editing['name']]);
        if ($used > 0) {
            $lowText .= ' '.match (true) {
                ! $keeps => __('admin.psites.feat_low_used', ['used' => $editUsed]),
                $isSwitch => __('admin.psites.feat_low_used_keep_switch', ['used' => $editUsed]),
                default => __('admin.psites.feat_low_used_keep_limit', ['used' => $editUsed, 'n' => PlanFeatureText::number($cap)]),
            };
        }
    }
@endphp
{{-- «Tính năng» of a website (board 04): one line per feature, its value on the right with «Sửa» and «Bỏ ghi đè — theo gói» --}}
<div class="flex flex-col gap-3.5">
    @unless ($canEdit)
        <p id="sf-lock" class="{{ $why }}"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" /><span>{{ $lockWhy }}</span></p>
    @endunless

    <section class="min-w-0 rounded-md border border-border bg-surface shadow-card" aria-label="{{ __('admin.psites.feat_list_label') }}">
        @foreach ($rows as $row)
            @php
                $usedText = SiteFeatureRows::usedText($row);
                $mine = ! $row['wide'] && $row['own'] !== null;
                $mayEdit = $may[$row['key']] ?? false;
                // what the customer pays for is never set by hand, whoever is signed in
                $bought = FeatureRegistry::bought($row['key']);
                $locked = ! $mayEdit || $bought;
                $rowToast = $lockToast($bought ? __('admin.psites.feat_err_bought_only') : $lockWhy);
            @endphp
            <div wire:key="sf-{{ $row['key'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-border px-4 py-3 last:border-b-0">
                <div class="min-w-0 flex-[1_1_16.25rem]">
                    <div class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $row['name'] }}</div>
                    <div class="mt-1 flex flex-wrap items-center gap-1.5">
                        @if ($mine)
                            <x-bs-admin::badge :soft="true" color="warning"><x-bs-admin::icon name="ri-pushpin" class="size-3.5" />{{ __('admin.psites.feat_src_own') }}</x-bs-admin::badge>
                        @else
                            <x-bs-admin::badge :soft="true" color="primary"><x-bs-admin::icon name="ri-price-tag-3" class="size-3.5" />{{ __($row['wide'] ? 'admin.psites.feat_src_customer' : 'admin.psites.feat_src_plan') }}</x-bs-admin::badge>
                        @endif
                        @if ($usedText !== null)
                            <span class="{{ $sub }}">{{ __('admin.psites.feat_used', ['used' => $usedText]) }}</span>
                        @endif
                        @if ($row['over'])
                            <x-bs-admin::badge :soft="true" color="warning"><x-bs-admin::icon name="ri-error-warning" class="size-3.5" />{{ __('admin.psites.feat_over') }}</x-bs-admin::badge>
                        @endif
                    </div>
                    @if ($mine)
                        <div class="mt-1 {{ $sub }}">{{ __('admin.psites.feat_plan_line', ['plan' => PlanChangePreview::format($row['key'], $row['plan'])]) }}@if (($row['note']['reason'] ?? null) !== null) · {{ $noteText($row['note']) }}@endif</div>
                    @endif
                </div>
                <div class="flex min-w-0 max-w-full flex-none flex-wrap items-center justify-end gap-2">
                    <span class="whitespace-nowrap font-semibold text-text-strong">{{ PlanChangePreview::format($row['key'], $row['value']) }}</span>
                    @if ($row['wide'])
                        @if ($canOpenCustomers && $customer !== null)
                            <x-bs-admin::button variant="outline" color="secondary" size="sm" :href="route('platform.tenants.show', $customer->ulid)" :title="__('admin.psites.change_plan_at_customer')">
                                {{ __('admin.psites.change_plan_at_customer') }}
                            </x-bs-admin::button>
                        @endif
                    @elseif ($locked)
                        <x-bs-admin::button variant="outline" color="secondary" size="sm" aria-disabled="true" :aria-label="__('admin.psites.feat_edit_aria', ['name' => $row['name']])" :data-sf-edit="$row['key']" x-on:click="{{ $rowToast }}">
                            <x-bs-admin::icon name="ri-lock" class="size-4" />{{ __('admin.psites.feat_edit') }}
                        </x-bs-admin::button>
                    @else
                        <x-bs-admin::button variant="outline" color="secondary" size="sm" :aria-label="__('admin.psites.feat_edit_aria', ['name' => $row['name']])" :data-sf-edit="$row['key']" wire:click="edit({{ Js::from($row['key']) }})">
                            <x-bs-admin::icon name="ri-edit" class="size-4" />{{ __('admin.psites.feat_edit') }}
                        </x-bs-admin::button>
                    @endif
                    @if ($mine)
                        @if ($locked)
                            <x-bs-admin::button variant="ghost" color="secondary" size="sm" aria-disabled="true" :title="__('admin.psites.feat_clear')" :aria-label="__('admin.psites.feat_clear_aria', ['name' => $row['name']])" x-on:click="{{ $rowToast }}">
                                {{ __('admin.psites.feat_clear') }}
                            </x-bs-admin::button>
                        @else
                            <x-bs-admin::button variant="ghost" color="secondary" size="sm" :title="__('admin.psites.feat_clear')" :aria-label="__('admin.psites.feat_clear_aria', ['name' => $row['name']])"
                                wire:click="clear({{ Js::from($row['key']) }})" wire:loading.attr="disabled" wire:target="clear">
                                {{ __('admin.psites.feat_clear') }}
                            </x-bs-admin::button>
                        @endif
                    @endif
                </div>
            </div>
        @endforeach
    </section>

    <x-bs-admin::modal model="open" size="form"
        :title="$editing ? __('admin.psites.feat_dlg_title', ['name' => $editing['name']]) : __('admin.psites.feat_dlg_save')"
        :subtitle="$editing ? ($editUsed !== null
            ? __('admin.psites.feat_dlg_sub', ['site' => $site->name, 'plan' => PlanChangePreview::format($editing['key'], $editing['plan']), 'used' => $editUsed])
            : __('admin.psites.feat_dlg_sub_nouse', ['site' => $site->name, 'plan' => PlanChangePreview::format($editing['key'], $editing['plan'])])) : null"
        :close-label="__('admin.psites.feat_dlg_close')">
        @if ($editing !== null)
            @if ($failureText !== null)
                <x-bs-admin::alert color="danger" icon="ri-close-circle">{{ $failureText }}</x-bs-admin::alert>
            @endif

            {{-- opening puts focus on the value (the modal moves focus in first) --}}
            @if ($isSwitch)
                <div>
                    <div id="sf-switch-l" class="mb-1.5 text-body font-medium text-text-strong">{{ __('admin.psites.feat_dlg_switch') }}</div>
                    <x-bs-admin::choice-cards pick="pick" labelledby="sf-switch-l" :options="[
                        ['value' => 'on', 'label' => __('admin.psites.feat_dlg_on'), 'checked' => $value === 'on'],
                        ['value' => 'off', 'label' => __('admin.psites.feat_dlg_off'), 'checked' => $value === 'off'],
                    ]" x-effect="open && setTimeout(() => (document.activeElement?.closest('[role=radiogroup]') ? null : ($el.querySelector('[role=radio][aria-checked=true]') ?? $el.querySelector('[role=radio]'))?.focus()), 60)" />
                </div>
            @else
                <div>
                    <label for="sf-value" class="mb-1.5 block text-body font-medium text-text-strong">
                        {{ __('admin.psites.feat_dlg_limit') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('admin.customers_dlg_required') }}</span>
                    </label>
                    <input id="sf-value" type="number" inputmode="numeric" min="0" step="1" placeholder="5"
                        wire:model.live.debounce.400ms="value" aria-invalid="{{ $valueBad ? 'true' : 'false' }}" @if ($valueBad) aria-describedby="sf-value-e" @endif
                        x-effect="open && setTimeout(() => (document.activeElement === $el || document.activeElement?.id === 'sf-reason' ? null : $el.focus()), 60)"
                        class="field block w-full max-w-50 rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text">
                    @if ($valueBad)
                        <x-bs-admin::field-error id="sf-value-e" class="mt-1.5">{{ $belowMin ? __('admin.plans_err_min', ['min' => PlanFeatureText::min($editing['key']), 'unit' => PlanFeatureText::unit($editing['key'])]) : __('admin.psites.feat_dlg_limit_error') }}</x-bs-admin::field-error>
                    @endif
                </div>
            @endif

            @if ($lowText !== null)
                <x-bs-admin::alert color="warning" icon="ri-error-warning" role="note">{{ $lowText }}</x-bs-admin::alert>
            @endif

            <div>
                <label for="sf-reason" class="mb-1.5 block text-body font-medium text-text-strong">
                    {{ __('admin.psites.feat_dlg_reason') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('admin.customers_dlg_required') }}</span>
                </label>
                <textarea id="sf-reason" wire:model="reason" maxlength="{{ Features::REASON_MAX }}" rows="3"
                    placeholder="{{ __('admin.psites.feat_dlg_reason_placeholder') }}" aria-invalid="{{ $reasonMissing ? 'true' : 'false' }}" @if ($reasonMissing) aria-describedby="sf-reason-e" @endif
                    class="field block min-h-22 w-full resize-y rounded border border-border-input bg-surface px-3 py-2 text-body text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text"></textarea>
                @if ($reasonMissing)
                    <x-bs-admin::field-error id="sf-reason-e" class="mt-1.5">{{ __('admin.psites.feat_dlg_reason_error') }}</x-bs-admin::field-error>
                @endif
            </div>
        @endif

        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
            <x-bs-admin::button color="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                <x-bs-admin::icon name="ri-save" class="size-4" wire:loading.remove wire:target="save" />
                <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="save" />
                <span>{{ $low ? __('admin.psites.feat_dlg_save_low') : __('admin.psites.feat_dlg_save') }}</span>
            </x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" marked dismiss="dismissToast" :undo="$undo !== null ? 'undoClear' : null" :seq="$toastSeq" />
</div>
