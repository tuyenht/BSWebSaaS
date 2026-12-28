{{-- What staff can do with invoice $r: record its number, ask again, or withdraw the request; $wide: on a card. --}}
@php $full = $wide ? 'w-full' : ''; @endphp
<div @class(['flex flex-col items-stretch gap-1.5', 'min-w-0 flex-1' => $wide])>
    @if ($r['can']['issue'])
        <x-bs-admin::button color="primary" :class="$full" wire:click="openIssue('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_issue'), 'kind' => $r['kind'], 'code' => $r['code']])">
            <x-bs-admin::icon name="ri-file-edit" class="size-4" />{{ __('admin.payments.inv_issue') }}
        </x-bs-admin::button>
    @endif
    @if ($r['can']['reissue'])
        <x-bs-admin::button variant="outline" color="secondary" :class="$full" wire:click="reissue('{{ $r['ulid'] }}')" wire:loading.attr="disabled" wire:target="reissue" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_reissue'), 'kind' => $r['kind'], 'code' => $r['code']])">
            <x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.payments.inv_reissue') }}
        </x-bs-admin::button>
    @endif
    @if ($r['can']['withdraw'])
        <x-bs-admin::button variant="outline" color="secondary" :class="$full" wire:click="openWithdraw('{{ $r['ulid'] }}')" :aria-label="__('admin.payments.inv_action_for', ['action' => __('admin.payments.inv_withdraw'), 'kind' => $r['kind'], 'code' => $r['code']])">
            <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" />{{ __('admin.payments.inv_withdraw') }}
        </x-bs-admin::button>
    @endif
</div>
