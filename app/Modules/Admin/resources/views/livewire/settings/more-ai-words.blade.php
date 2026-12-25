@php
    use App\Modules\Billing\Actions\RequestAiTopup;
    use Illuminate\Support\Str;

    // «Mua thêm dung lượng» and the dialog «Liên hệ để mua thêm» (design board c-han-ngach-ai-va-mua-them): the
    // dialog asks, says that the request was sent, or shows the one that is open already.
    $glyph = 'size-ic shrink-0';
    $box = 'm-0 rounded-md bg-surface-hover px-2.5 py-2 text-small text-text [overflow-wrap:anywhere]';
    $at = fn (?\DateTimeInterface $utc): string => $time->forDisplay($utc)?->format('H:i, d/m') ?? '';
    $asks = $sent === '' && $open === null;
    // the code in bold, as drawn; the sentence and the code are both escaped
    $codeLine = fn (string $code): string => str_replace(':code', '<b>'.e($code).'</b>', e(__('admin.pu.ask_code')));
    // the dialog's sentence in place of the form, also read out when it arrives
    $told = match (true) {
        $sent !== '' => __('admin.pu.ask_sent'),
        $open === null => '',
        $open['own'] => __('admin.pu.ask_open_own', ['at' => $at($open['sent_at'])]),
        default => __('admin.pu.ask_open_other', ['name' => trim($open['asker'] ?? '') === '' ? Str::ucfirst(__('billing.ai_topup.someone')) : $open['asker'], 'at' => $at($open['sent_at'])]),
    };
@endphp
<div>
    @if ($mayAsk)
        <section class="flex min-w-0 flex-col rounded-md border border-border bg-surface shadow-card" aria-labelledby="pu-buy-h" data-pu-buy>
            <div class="flex flex-wrap items-center gap-2 border-b border-border px-4 py-3">
                <x-bs-admin::icon name="ri-shopping-bag-3" :class="$glyph.' text-primary-text'" />
                <h2 id="pu-buy-h" class="m-0 min-w-0 flex-[1_1_9rem] text-body font-semibold text-text-strong">{{ __('admin.pu.buy') }}</h2>
            </div>
            <div class="flex flex-wrap items-center gap-3 px-4 py-3.5">
                <x-bs-admin::icon name="ri-customer-service-2" :class="$glyph.' text-primary-text'" />
                <span class="min-w-0 flex-[1_1_13rem] text-body text-text">{{ __('admin.pu.ask_text') }}</span>
                <x-bs-admin::button variant="outline" color="primary" wire:click="start" wire:loading.attr="disabled" wire:target="start" aria-haspopup="dialog" data-pu-ask-more>
                    <x-bs-admin::icon name="ri-mail-send" :class="$glyph" />
                    <span>{{ __('admin.pu.ask_title') }}</span>
                </x-bs-admin::button>
            </div>
        </section>

        {{-- While it sends it does not close, so its answer is always seen. --}}
        <x-bs-admin::modal model="isOpen" size="form" wire:loading.attr="aria-busy" wire:target="send">
            <x-slot:heading><span class="flex items-center gap-2.5"><span class="inline-flex size-8.5 shrink-0 items-center justify-center rounded-full bg-primary-soft text-primary-text"><x-bs-admin::icon name="ri-customer-service-2" :class="$glyph" /></span>{{ __('admin.pu.ask_title') }}</span></x-slot:heading>
            <x-bs-admin::sr-live>{{ $told }}</x-bs-admin::sr-live>
            @if ($asks)
                <p class="m-0 text-body text-text">{{ __('admin.pu.ask_text') }}</p>
                <p class="m-0 text-small text-text-muted">{{ __('admin.pu.ask_kind', ['kind' => __('admin.pu.ask_kind_words')]) }}</p>
                @if ($before !== null)
                    <p class="{{ $box }}" data-pu-ask-before><b>{{ __('admin.pu.ask_before', ['code' => $before['code'], 'at' => $at($before['closed_at'])]) }}</b> {{ $before['result'] }}</p>
                @endif
                <div class="flex flex-col gap-1" x-data="{ get count() { return [...(this.$wire.message ?? '')].length; } }">
                    <label for="pu-ask-message" class="text-body font-semibold text-text-strong">{{ __('admin.pu.ask_message') }}</label>
                    <x-bs-admin::textarea id="pu-ask-message" rows="3" maxlength="{{ RequestAiTopup::MESSAGE_MAX }}" wire:model="message" wire:loading.attr="readonly" wire:target="send"
                        aria-describedby="pu-ask-count" placeholder="{{ __('admin.pu.ask_message_ph') }}" />
                    <span id="pu-ask-count" class="self-end text-caption text-text-muted tabular-nums"><span x-text="count">{{ mb_strlen($message) }}</span>/{{ RequestAiTopup::MESSAGE_MAX }}</span>
                </div>
                @if ($failed)
                    <x-bs-admin::field-error data-pu-ask-failed>{{ __('admin.pu.ask_failed') }}</x-bs-admin::field-error>
                @endif
            @elseif ($sent !== '')
                <p class="m-0 flex items-start gap-2 text-body font-semibold text-success-text" data-pu-ask-sent><x-bs-admin::icon name="ri-checkbox-circle" :class="$glyph.' mt-px'" />{{ $told }}</p>
                <p class="{{ $box }}">{!! $codeLine($sent) !!}</p>
            @else
                <p class="m-0 flex items-start gap-2 text-body font-semibold text-text" data-pu-ask-open><x-bs-admin::icon name="ri-time" :class="$glyph.' mt-px text-primary-text'" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ $told }}</span></p>
                <p class="{{ $box }}">{!! $codeLine($open['code']) !!}</p>
                @if ($open['message'] !== null)
                    <p class="m-0 whitespace-pre-line text-small text-text-muted [overflow-wrap:anywhere]">{{ __('admin.pu.ask_open_message', ['message' => $open['message']]) }}</p>
                @endif
            @endif
            <x-slot:footer>
                <x-bs-admin::button id="pu-ask-close" variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.dismiss') }}</x-bs-admin::button>
                @if ($asks)
                    <x-bs-admin::button color="primary" wire:click="send" wire:loading.attr="disabled" wire:target="send">
                        <x-bs-admin::icon :name="$failed ? 'ri-refresh' : 'ri-mail-send'" :class="$glyph" wire:loading.remove wire:target="send" />
                        <x-bs-admin::icon name="ri-loader-4" :class="$glyph.' animate-spin motion-reduce:animate-none'" wire:loading wire:target="send" />
                        <span wire:loading.remove wire:target="send">{{ __($failed ? 'admin.pu.ask_retry' : 'admin.pu.ask_send') }}</span>
                        <span wire:loading wire:target="send">{{ __('admin.pu.ask_sending') }}</span>
                    </x-bs-admin::button>
                @endif
            </x-slot:footer>
        </x-bs-admin::modal>
    @endif
</div>
