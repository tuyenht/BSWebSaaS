{{-- Step 3: what is paid, who the invoice is made out to, and how it will be paid. --}}
@php
    use App\Modules\Admin\Support\Billing\OrderText;
    $row = 'flex items-baseline justify-between gap-3 border-b border-border px-3.5 py-2.5 last:border-b-0';
    $pairs = $company
        ? [['admin.nw.company', $companyName], ['admin.bl.tax_code', $companyTax], ['admin.bl.address', $companyAddress], ['admin.nw.email', $companyEmail]]
        : [['admin.bl.buyer_name', $personName], ['admin.nw.email', $personEmail]];
@endphp
<div class="grid grid-cols-1 items-start gap-4 @min-[43.75rem]/nw:grid-cols-2">
    <div class="{{ $card }}">
        <div class="{{ $body }}">
            <h2 class="{{ $h2 }}" tabindex="-1" data-nw-focus>{{ __('admin.nw.confirm') }}</h2>
            <dl class="m-0 rounded-md border border-border" aria-label="{{ __('admin.nw.summary') }}">
                @foreach ($lines as [$what, $amount])
                    <div class="{{ $row }}"><dt class="min-w-0 [overflow-wrap:anywhere]">{{ $what }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong">{{ $amount }}</dd></div>
                @endforeach
                <div class="{{ $row }} bg-surface-muted text-lead"><dt class="min-w-0">{{ __($quote['cycle'] === 'yearly' ? 'admin.nw.total_year' : 'admin.nw.total_month') }}</dt><dd class="m-0 shrink-0 whitespace-nowrap text-end font-semibold tabular-nums text-text-strong" data-nw-total>{{ OrderText::vnd($quote['amount']) }}</dd></div>
            </dl>
            <div class="flex min-w-0 flex-col gap-3" data-nw-buyer>
                <label class="flex min-h-hit cursor-pointer items-center gap-2.5 text-body font-medium text-text">
                    <input type="checkbox" wire:model.live="company" aria-describedby="nw-buyer-h" class="tick-box shrink-0"> {{ __('admin.nw.for_company') }}
                </label>
                @if (! $company)
                    <p class="{{ $hint }}">{{ __('admin.nw.for_company_hint') }}</p>
                @endif
                @if ($asksBuyer)
                    @if ($company)
                        <x-bs-admin::input id="nw-company" wire:key="nw-company" :label="__('admin.nw.company')" wire:model="companyName" maxlength="255" autocomplete="organization" required />
                        <x-bs-admin::input id="nw-tax" wire:key="nw-tax" :label="__('admin.bl.tax_code')" wire:model="companyTax" maxlength="14" autocomplete="off" required />
                        <x-bs-admin::input id="nw-company-address" wire:key="nw-company-address" :label="__('admin.bl.address')" wire:model="companyAddress" maxlength="400" autocomplete="street-address" required />
                        <x-bs-admin::input id="nw-company-email" wire:key="nw-company-email" type="email" :label="__('admin.nw.email')" wire:model="companyEmail" maxlength="254" autocomplete="email" required />
                    @else
                        <x-bs-admin::input id="nw-person" wire:key="nw-person" :label="__('admin.bl.buyer_name')" wire:model="personName" maxlength="255" autocomplete="name" required />
                        <x-bs-admin::input id="nw-person-email" wire:key="nw-person-email" type="email" :label="__('admin.nw.email')" wire:model="personEmail" maxlength="254" autocomplete="email" required />
                    @endif
                @else
                    <div class="min-w-0">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <span class="text-body font-medium text-text">{{ __('admin.nw.invoice_for') }}</span>
                            <x-bs-admin::button size="sm" variant="ghost" color="secondary" wire:click="editBuyer" :aria-label="__('admin.nw.edit_buyer')">{{ __('admin.nw.edit') }}</x-bs-admin::button>
                        </div>
                        <dl class="m-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-body">
                            @foreach ($pairs as [$key, $value])
                                <dt class="text-text-muted">{{ __($key) }}</dt><dd class="m-0 font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $value }}</dd>
                            @endforeach
                        </dl>
                    </div>
                @endif
                <p class="{{ $hint }}" id="nw-buyer-h">{{ __('admin.nw.buyer_later') }}@if ($companyKnown && ! $company) <b class="font-semibold text-warning-text" data-nw-replaces>{{ __('admin.nw.buyer_replaces') }}</b>@endif</p>
            </div>
        </div>
    </div>
    <div class="{{ $card }}">
        <div class="{{ $body }}">
            <h2 class="{{ $h2 }}">{{ __('admin.nw.by_transfer') }}</h2>
            @if ($account === null)
                <x-bs-admin::alert color="warning" icon="ri-bank-card" role="status" data-nw-no-account>{{ __('billing.refusal.transfer_account_missing') }}</x-bs-admin::alert>
            @else
                <dl class="m-0 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-body">
                    <dt class="text-text-muted">{{ __('admin.bl.to.amount') }}</dt><dd class="m-0 whitespace-nowrap font-semibold tabular-nums text-text-strong">{{ OrderText::vnd($quote['amount']) }}</dd>
                    <dt class="text-text-muted">{{ __('admin.nw.account') }}</dt><dd class="m-0 font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $account }}</dd>
                </dl>
            @endif
            <p class="m-0 flex items-start gap-1.5 text-small text-text-muted"><x-bs-admin::icon name="ri-qr-code" class="mt-0.5 size-4 shrink-0" /><span>{{ $website === '' ? __('admin.nw.code_after', ['days' => $days]) : __('admin.nw.code_after_kept') }}</span></p>
            <p class="m-0 flex items-start gap-1.5 text-small text-text-muted"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /><span>{{ $website === '' ? __('admin.nw.what_happens', ['days' => $days]) : __('admin.nw.what_happens_kept', ['name' => $website]) }}</span></p>
        </div>
    </div>
</div>
