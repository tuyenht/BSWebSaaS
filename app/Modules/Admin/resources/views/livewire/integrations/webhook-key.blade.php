@php
    // The webhook's signing key, under its address (board c-integrations-sign, «Khóa ký (X-Signature)»). The page
    // holds only the last four characters ($webhookKeyEnd); the lazy part bsWebhookKey (admin-webhook-key.js) asks the
    // server for the whole key when «Hiện» or «Chép» is pressed and forgets it again. A support
    // visit gets the masked line only. $small, $chipIcon: the page's.
    $muted = 'text-caption leading-normal text-text-muted';
    $notice = 'mt-2 rounded-md border !px-3 !py-2 !text-caption !leading-normal !text-text';
    $lostLine = 'flex flex-wrap items-center gap-2';
    $keyBox = 'rounded border border-border-strong bg-surface px-2.5 py-1.5 font-mono text-caption tracking-wide text-text-strong [overflow-wrap:anywhere]';
    $masked = '•••• •••• •••• ';
    $keyWords = [
        'masked' => $masked,
        'maskedSay' => __('admin.int.wh_key_masked', ['end' => ':end']),
        'fullSay' => __('admin.int.wh_key_full'),
        'news' => ['copied' => __('admin.int.wh_key_copied'), 'renewed' => __('admin.int.wh_key_renewed'), 'manual' => __('admin.int.wh_key_manual')],
        'question' => ['title' => __('admin.int.wh_key_ask'), 'ok' => __('admin.int.wh_key_renew'), 'danger' => true],
    ];
@endphp
<div class="rounded-md border border-border bg-surface-muted px-3 py-2.5" data-int-webhook-key wire:key="int-webhook-key">
    <h4 class="mb-1 flex items-center gap-1.5 text-caption font-semibold text-text"><x-bs-admin::icon name="ri-key-2" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_title') }}</h4>
    <p class="mb-2 {{ $muted }}">{{ __('admin.int.wh_key_about') }}</p>
    @if ($webhookKeyEnd === '')
        <p class="flex items-start gap-1.5 {{ $muted }}" wire:key="int-webhook-key-none"><x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span class="min-w-0">{{ __('admin.int.wh_key_none') }}</span></p>
    @elseif ($supportVisit)
        <code aria-label="{{ __('admin.int.wh_key_masked', ['end' => $webhookKeyEnd]) }}" role="img" class="{{ $keyBox }} block" wire:key="int-webhook-key-masked">{{ $masked.$webhookKeyEnd }}</code>
        <p class="mt-1.5 flex items-start gap-1.5 {{ $muted }}"><x-bs-admin::icon name="ri-lock" class="{{ $small }} mt-0.5" /><span class="min-w-0">{{ __('admin.support.locked') }}</span></p>
    @else
        <div x-ignore wire:ignore.self data-bs-lazy="bsWebhookKey" x-data="bsWebhookKey({{ \Illuminate\Support\Js::from($keyWords) }})" wire:key="int-webhook-key-has">
            <div class="flex flex-wrap items-center gap-2">
                <span class="sr-only" x-ref="say" x-text="say()">{{ __('admin.int.wh_key_masked', ['end' => $webhookKeyEnd]) }}</span>
                <code x-ref="code" x-text="text()" aria-hidden="true" x-bind:aria-hidden="key === '' ? 'true' : null"
                      class="min-w-0 flex-[1_1_min(100%,16rem)] {{ $keyBox }}">{{ $masked.$webhookKeyEnd }}</code>
                <div class="flex flex-wrap items-center gap-2" data-bs-lazy-wait>
                    {{-- one button for both, so the focus stays on it when its word changes --}}
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" x-ref="show" x-on:click="key === '' ? show() : mask()" x-bind:aria-disabled="busy !== '' && key === '' ? 'true' : 'false'">
                        <span class="inline-flex items-center gap-1.5" x-show="key === ''"><x-bs-admin::icon name="ri-eye" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_show') }}</span>
                        <span class="inline-flex items-center gap-1.5" x-show="key !== ''" x-cloak><x-bs-admin::icon name="ri-eye-off" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_hide') }}</span>
                    </x-bs-admin::button>
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" x-ref="copy" x-on:click="copy()" x-bind:aria-disabled="busy !== '' ? 'true' : 'false'">
                        <x-bs-admin::icon name="ri-file-copy" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_copy') }}
                    </x-bs-admin::button>
                    <x-bs-admin::button size="sm" variant="outline" color="danger" x-ref="renew" x-on:click="question()" x-bind:aria-disabled="busy !== '' ? 'true' : 'false'">
                        <x-bs-admin::icon name="ri-refresh" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_renew') }}
                    </x-bs-admin::button>
                </div>
            </div>
            <p class="mt-1.5 {{ $muted }}" x-show="key !== ''" x-cloak>{{ __('admin.int.wh_key_until') }}</p>
            {{-- read out from a line that stays in the page; the boxes below only show it --}}
            <x-bs-admin::sr-live x-text="news()" />
            @foreach (['copied' => ['success', 'ri-checkbox-circle-fill'], 'renewed' => ['warning', 'ri-alert'], 'manual' => ['warning', 'ri-alert']] as $said => [$tone, $sign])
                <template x-if="said === '{{ $said }}'">
                    <x-bs-admin::alert :color="$tone" role="note" class="{{ $notice }} {{ $tone === 'success' ? 'border-success-text/25' : 'border-warning-text/25' }}" data-int-webhook-key-said="{{ $said }}"><span class="flex items-start gap-2"><x-bs-admin::icon :name="$sign" class="{{ $small }} mt-0.5 {{ $tone === 'success' ? 'text-success-text' : 'text-warning-text' }}" /><span class="min-w-0">{{ $keyWords['news'][$said] }}</span></span></x-bs-admin::alert>
                </template>
            @endforeach
            @foreach (['lost' => 'admin.int.wh_key_lost', 'unsure' => 'admin.int.wh_key_unsure', 'wait' => 'admin.int.wh_key_wait', 'plan' => 'admin.int.tools_locked', 'none' => 'admin.int.wh_key_none', 'refused' => 'admin.int.wh_key_refused'] as $problem => $words)
                <template x-if="problem === '{{ $problem }}'">
                    <x-bs-admin::alert color="danger" class="{{ $notice }} border-danger-text/25" data-int-webhook-key-problem="{{ $problem }}"><div class="{{ $lostLine }}">
                        <span class="flex min-w-0 flex-[1_1_11rem] items-start gap-2"><x-bs-admin::icon :name="in_array($problem, ['lost', 'unsure'], true) ? 'ri-wifi-off' : 'ri-error-warning'" class="{{ $small }} mt-0.5 text-danger-text" /><span class="min-w-0">{{ __($words) }}</span></span>
                        @if (in_array($problem, ['lost', 'unsure', 'wait'], true))
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="again()"><x-bs-admin::icon name="ri-restart" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_retry') }}</x-bs-admin::button>
                        @endif
                    </div></x-bs-admin::alert>
                </template>
            @endforeach
            {{-- the part itself could not be downloaded: the buttons go and this line offers it again --}}
            <div data-bs-lazy-error>
                <div class="mt-2 rounded-md border px-3 py-2 text-caption leading-normal text-text {{ $lostLine }} border-danger-text/25 bg-danger-soft">
                    <span class="flex min-w-0 flex-[1_1_11rem] items-start gap-2"><x-bs-admin::icon name="ri-wifi-off" class="{{ $small }} mt-0.5 text-danger-text" /><span class="min-w-0">{{ __('admin.int.wh_key_lost') }}</span></span>
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" data-bs-lazy-retry><x-bs-admin::icon name="ri-restart" class="{{ $chipIcon }}" />{{ __('admin.int.wh_key_retry') }}</x-bs-admin::button>
                </div>
            </div>
            <p class="mt-1.5 {{ $muted }}">{{ __('admin.int.wh_key_logged') }}</p>
            <x-bs-admin::confirm-dialog state="ask" icon="ri-key-2" ok-icon="ri-refresh" confirm="renew()" cancel="keep()">
                <p>{{ __('admin.int.wh_key_ask_line') }}</p>
            </x-bs-admin::confirm-dialog>
        </div>
    @endif
</div>
