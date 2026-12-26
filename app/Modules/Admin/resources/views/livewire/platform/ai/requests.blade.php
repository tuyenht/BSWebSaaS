@php
    use App\Modules\Billing\Actions\CloseAiTopupRequest;
    use App\Modules\Billing\Support\AiTopupDesk;
    use App\Modules\Billing\Support\AiTopupKind;
    use App\Modules\Billing\Support\AiTopupStatus;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    // «Yêu cầu mua thêm» (design board c-dieu-phoi-ai): the staff's list of customers' requests and the dialog that
    // closes one. Each state is said in words and with an icon, never by its colour alone.
    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong';
    $sub = 'm-0 text-small text-text-muted [overflow-wrap:anywhere]';
    $facts = 'm-0 flex flex-wrap gap-x-3.5 gap-y-0.5 text-small text-text-muted *:min-w-0 *:[overflow-wrap:anywhere]';
    $glyph = 'size-[1.15em] shrink-0';
    $warn = 'm-0 mt-0.5 flex items-start gap-1.5 rounded-md px-2.5 py-1.5 text-small [overflow-wrap:anywhere]';
    $tone = ['warn' => 'bg-warning/12 text-warning-text', 'danger' => 'bg-danger/10 text-danger-text'];
    $status = [
        AiTopupStatus::New->value => ['info', 'ri-mail-unread'],
        AiTopupStatus::InProgress->value => ['warning', 'ri-time'],
        AiTopupStatus::Done->value => ['success', 'ri-checkbox-circle'],
    ];
    $number = fn (int $n): string => (string) Number::format($n, locale: app()->getLocale());
    // from the limit the closed ones are counted to, every figure says «at least»
    $many = fn (int $n): string => $n >= AiTopupDesk::COUNTED ? $number(AiTopupDesk::COUNTED).'+' : $number($n);
    $units = fn (?int $n, AiTopupKind $kind): string => $n === null ? __('admin.aic.rq_left_unread') : __($kind === AiTopupKind::Images ? 'admin.aic.units_images' : 'admin.pu.amount', ['n' => $number($n)]);
    $today = $time->now();
    $when = function (?\DateTimeInterface $utc) use ($time, $today): string {
        $at = $time->forDisplay($utc);

        return match (true) {
            $at === null => '—',
            $at->isSameDay($today) => __('admin.aic.log_today', ['time' => $at->format('H:i')]),
            $at->isSameDay($today->subDay()) => __('admin.aic.rq_yesterday', ['time' => $at->format('H:i')]),
            default => $at->format($at->year === $today->year ? 'd/m H:i' : 'd/m/Y H:i'),
        };
    };
    $other = fn (array $row): string => $row['other'] === null || $row['status'] === AiTopupStatus::Done ? ''
        : __('admin.aic.rq_other', ['code' => $row['other']['code'], 'site' => $row['other']['site'], 'kind' => __('admin.aic.rq_kind_'.$row['kind']->value)]);
    $none = $counts !== null && $counts['open'] + $counts['done'] === 0;
    $busy = 'pick,retry';
    // read out when it changes; the same words stand in the list
    $told = match (true) {
        $counts === null || $none => '',
        $rows === [] => __($filter === 'done' ? 'admin.aic.rq_none_done' : 'admin.aic.rq_none_open'),
        $more === 'end' => __('admin.aic.rq_more_end'),
        default => '',
    };
@endphp
<div x-data class="flex min-w-0 flex-col"
     x-on:ai-rq-focus.window="$nextTick(() => requestAnimationFrame(() => { const row = document.getElementById($event.detail.id); if (row) { row.focus(); row.scrollIntoView({ block: 'nearest' }); } }))">
    <x-bs-admin::sr-live>{{ $told }}</x-bs-admin::sr-live>
    <section class="min-w-0 rounded-md border border-border bg-surface shadow-card" aria-labelledby="ai-rq-t">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-4 py-3">
            <div class="min-w-0 flex-[1_1_13.75rem]">
                <h2 class="{{ $h2 }}" id="ai-rq-t">{{ __('admin.aic.rq_title') }}</h2>
                <p class="{{ $sub }}">{{ __('admin.aic.rq_text') }}</p>
            </div>
        </div>
        <div wire:loading.delay wire:target="{{ $busy }}" role="status">
            <p class="{{ $sub }} flex items-center gap-1.5 px-4 py-3"><x-bs-admin::icon name="ri-loader-4" :class="$glyph" />{{ __('admin.aic.rq_loading') }}</p>
        </div>
        @if ($counts === null)
            <div class="flex flex-col items-start gap-3 px-4 py-5" role="alert" data-rq-error>
                <h2 class="{{ $h2 }}">{{ __('admin.aic.rq_error') }}</h2>
                <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.error_text') }}</p>
                <x-bs-admin::button color="primary" wire:click="retry" wire:loading.attr="disabled" wire:target="retry"><x-bs-admin::icon name="ri-refresh" :class="$glyph" />{{ __('admin.aic.retry') }}</x-bs-admin::button>
            </div>
        @elseif ($none)
            <div class="flex flex-col items-start gap-3 px-4 py-5" data-rq-none>
                <x-bs-admin::icon name="ri-customer-service-2" class="size-[calc(1.75rem+var(--user-text-boost))] text-primary-text" />
                <h2 class="{{ $h2 }}">{{ __('admin.aic.rq_none') }}</h2>
                <p class="m-0 max-w-[66ch] text-body">{{ __('admin.aic.rq_none_text') }}</p>
            </div>
        @else
            <div class="flex flex-wrap gap-2 px-4 pt-4" role="group" aria-label="{{ __('admin.aic.rq_filter') }}">
                @foreach (['open' => $many($counts['open']), 'done' => $many($counts['done']), 'all' => $many($counts['open'] + $counts['done'])] as $key => $n)
                    <button type="button" wire:key="ai-rq-f-{{ $key }}" wire:click="pick('{{ $key }}')" aria-pressed="{{ $filter === $key ? 'true' : 'false' }}"
                        @class(['inline-flex min-h-11 items-center gap-1.5 whitespace-nowrap rounded-full border px-3 text-small focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text', 'border-primary-text bg-primary-soft font-semibold text-primary-text' => $filter === $key, 'border-border-input bg-surface text-text-strong' => $filter !== $key])>{{ __('admin.aic.rq_filter_'.$key) }} <b class="font-semibold text-text-muted">{{ $n }}</b></button>
                @endforeach
            </div>
            @if ($rows === [])
                <p class="{{ $sub }} p-4">{{ __($filter === 'done' ? 'admin.aic.rq_none_done' : 'admin.aic.rq_none_open') }}</p>
            @else
                <ul class="m-0 mt-2 flex list-none flex-col p-0 motion-safe:transition-opacity" role="list" wire:loading.delay.class="pointer-events-none opacity-55" wire:target="{{ $busy }}">
                    @foreach ($rows as $row)
                        @php
                            [$ink, $icon] = $status[$row['status']->value];
                            $done = $row['status'] === AiTopupStatus::Done;
                            [$siteTone, $siteText] = match (true) {
                                $row['customer_trashed'] => ['danger', __('admin.aic.rq_customer_closed')],
                                $row['site_trashed'] => ['danger', __('admin.aic.rq_site_trashed')],
                                in_array($row['site_status'], ['suspended', 'paused'], true) => ['warn', __('admin.aic.rq_site_paused')],
                                $row['customer_status'] === 'suspended' => ['warn', __('admin.aic.rq_customer_suspended')],
                                default => ['warn', ''],
                            };
                            $of = ['code' => $row['code'], 'name' => $row['customer']];
                            $asker = trim($row['asker'] ?? '');
                            // null: the account is gone; an empty name: an account without one
                            $from = match (true) {
                                $row['asker'] === null => __('admin.aic.rq_from', ['name' => __('admin.wfb.actor_gone')]),
                                $asker === '' => __('admin.aic.rq_from', ['name' => '—']),
                                default => __('admin.aic.rq_from_role', ['name' => $asker, 'role' => $row['asker_role'] ?? __('admin.aic.rq_not_member')]),
                            };
                            $who = implode(' · ', array_filter([trim($row['by'] ?? ''), $row['by_role'], $when($done ? $row['closed_at'] : $row['taken_at'])], fn (?string $part): bool => $part !== null && $part !== ''));
                            $id = 'ai-rq-'.$row['ulid'];
                        @endphp
                        <li id="{{ $id }}" tabindex="-1" wire:key="{{ $id }}" data-rq="{{ $row['code'] }}" data-rq-status="{{ $row['status']->value }}"
                            @class(['grid grid-cols-1 gap-x-4 gap-y-1.5 border-t border-border px-4 py-3.5 first:border-t-0 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-text md:grid-cols-[minmax(0,1fr)_auto]', 'shadow-[inset_3px_0_0_var(--color-primary-text)]' => $row['status'] === AiTopupStatus::New])>
                            <div class="flex min-w-0 flex-col gap-1">
                                <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 font-semibold text-text-strong"><span class="min-w-0 [overflow-wrap:anywhere]">{{ $row['customer'] }}</span> <x-bs-admin::badge :color="$ink" soft class="whitespace-nowrap"><x-bs-admin::icon :name="$icon" :class="$glyph" />{{ __('admin.aic.rq_status_'.$row['status']->value) }}</x-bs-admin::badge></div>
                                <div class="{{ $facts }}"><span>{{ $row['address'] ?? $row['site'] }}</span> <span>{{ $row['code'] }}</span> <span>{{ __('admin.aic.rq_kind', ['kind' => __('admin.aic.rq_kind_'.$row['kind']->value)]) }}</span> <span>{{ __('admin.aic.rq_sent', ['at' => $when($row['sent_at'])]) }}</span></div>
                                <div class="{{ $facts }}"><span>{{ $from }}</span> <span>{{ __('admin.aic.rq_left_sent', ['n' => $units($row['left_when_sent'], $row['kind'])]) }}</span> <span data-rq-left>{{ __('admin.aic.rq_left_now', ['n' => $units($left[$row['kind']->value][$row['customer_ulid'] ?? ''] ?? null, $row['kind'])]) }}</span></div>
                                @if ($siteText !== '')
                                    <p class="{{ $warn }} {{ $tone[$siteTone] }}"><x-bs-admin::icon name="ri-error-warning" :class="$glyph.' mt-0.5'" /><span>{{ $siteText }}</span></p>
                                @endif
                                @if ($other($row) !== '')
                                    <p class="{{ $warn }} {{ $tone['warn'] }}" data-rq-other><x-bs-admin::icon name="ri-git-merge" :class="$glyph.' mt-0.5'" /><span>{{ $other($row) }}</span></p>
                                @endif
                                @if (isset($raced[$row['ulid']]))
                                    <x-bs-admin::alert color="warning" icon="ri-user-shared" role="status" class="mt-0.5 [overflow-wrap:anywhere]" data-rq-raced>{{ $raced[$row['ulid']] }} {{ __('admin.aic.rq_race_row') }}</x-bs-admin::alert>
                                @endif
                                @if ($row['message'] !== null)
                                    <p class="m-0 mt-0.5 whitespace-pre-line rounded-md bg-surface-muted px-2.5 py-1.5 text-body text-text [overflow-wrap:anywhere]">«{{ $row['message'] }}»</p>
                                @else
                                    <p class="{{ $sub }}">{{ __('admin.aic.rq_no_message') }}</p>
                                @endif
                                @if ($row['status'] !== AiTopupStatus::New)
                                    <p class="{{ $sub }} flex items-start gap-1"><x-bs-admin::icon name="ri-user" :class="$glyph.' mt-0.5'" /><span>{{ __($done ? 'admin.aic.rq_closed_by' : 'admin.aic.rq_handled_by', ['who' => $who]) }}</span></p>
                                @endif
                                @if ($done)
                                    <p class="m-0 mt-0.5 text-body text-text [overflow-wrap:anywhere]"><b>{{ __('admin.aic.rq_result') }}</b> {{ $row['result'] }}</p>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-start gap-2 md:justify-end">
                                @if ($opensCustomers && $row['customer_ulid'] !== null)
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="route('platform.tenants.show', $row['customer_ulid'])" aria-label="{{ __('admin.aic.rq_profile_of', $of) }}"><x-bs-admin::icon name="ri-user-search" :class="$glyph" />{{ __('admin.aic.rq_profile') }}</x-bs-admin::button>
                                @endif
                                @if ($row['status'] === AiTopupStatus::New)
                                    <x-bs-admin::button size="sm" color="primary" wire:click="take({{ Js::from($row['ulid']) }})" wire:loading.attr="disabled" wire:target="take" aria-label="{{ __('admin.aic.rq_take_of', $of) }}"><x-bs-admin::icon name="ri-hand-heart" :class="$glyph" />{{ __('admin.aic.rq_take') }}</x-bs-admin::button>
                                @elseif (! $done)
                                    <x-bs-admin::button size="sm" color="primary" wire:click="askResult({{ Js::from($row['ulid']) }})" wire:loading.attr="disabled" wire:target="askResult" aria-label="{{ __('admin.aic.rq_close_of', $of) }}"><x-bs-admin::icon name="ri-check-double" :class="$glyph" />{{ __('admin.aic.rq_close') }}</x-bs-admin::button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($next !== null || $more !== '')
                    <div class="flex flex-col items-center gap-1.5 border-t border-border px-4 pt-3 pb-4" data-rq-more>
                        <div wire:loading wire:target="showMore" role="status"><p class="{{ $sub }} flex items-center gap-1.5"><x-bs-admin::icon name="ri-loader-4" :class="$glyph" />{{ __('admin.aic.rq_more_loading') }}</p></div>
                        @if ($more === 'end')
                            <p class="{{ $sub }}">{{ __('admin.aic.rq_more_end') }}</p>
                        @else
                            @if ($more === 'failed')
                                <x-bs-admin::field-error wire:loading.remove wire:target="showMore">{{ __('admin.aic.rq_more_failed') }}</x-bs-admin::field-error>
                            @endif
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="showMore" wire:loading.attr="disabled" wire:target="showMore"><x-bs-admin::icon :name="$more === 'failed' ? 'ri-refresh' : 'ri-arrow-down'" :class="$glyph" />{{ __($more === 'failed' ? 'admin.aic.retry' : 'admin.aic.rq_more') }}</x-bs-admin::button>
                        @endif
                    </div>
                @endif
            @endif
        @endif
    </section>

    {{-- While it saves it does not close, so its answer is always seen. When somebody else closed the request, the
         button that opened the dialog is gone: its row takes the focus back. `void`: Alpine calls a function an
         expression gives back, and $watch gives back the one that stops it. --}}
    <x-bs-admin::modal model="isClosing" size="form" wire:loading.attr="aria-busy" wire:target="close"
        x-init="void $wire.$watch('isClosing', (on) => { if (! on && $wire.closeRaced !== '') $dispatch('ai-rq-focus', { id: 'ai-rq-' + $wire.closing }) })"
        :title="__('admin.aic.rq_close_title', ['code' => $dialog['code'] ?? ''])" :subtitle="$dialog === null ? null : __('admin.aic.rq_close_text', ['name' => $dialog['customer']])" :close-label="__('admin.aic.rq_dismiss')">
        <div class="flex flex-col gap-1.5">
            <label for="ai-rq-res" class="text-body font-medium text-text-strong">{{ __('admin.aic.rq_result_label') }}</label>
            <x-bs-admin::textarea id="ai-rq-res" rows="2" maxlength="{{ CloseAiTopupRequest::RESULT_MAX }}" wire:model="result" autofocus
                wire:loading.attr="readonly" wire:target="close" :readonly="$closeRaced !== ''"
                aria-invalid="{{ $errors->has('result') ? 'true' : 'false' }}" aria-describedby="ai-rq-res-e" placeholder="{{ __('admin.aic.rq_result_ph') }}" />
            <div id="ai-rq-res-e">
                @error('result')
                    <x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>
                @enderror
            </div>
        </div>
        @if ($dialog !== null && $other($dialog) !== '')
            <p class="{{ $warn }} {{ $tone['warn'] }}"><x-bs-admin::icon name="ri-git-merge" :class="$glyph.' mt-0.5'" /><span>{{ $other($dialog) }}</span></p>
        @endif
        @if ($closeFailed)
            <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ __('admin.aic.rq_save_failed') }}</x-bs-admin::alert>
        @endif
        @if ($closeRaced !== '')
            <x-bs-admin::alert color="warning" icon="ri-user-shared" class="[overflow-wrap:anywhere]">{{ $closeRaced }} {{ __('admin.aic.rq_race_unsent') }}</x-bs-admin::alert>
        @endif
        <x-slot:footer>
            <x-bs-admin::button id="ai-rq-dismiss" variant="outline" color="secondary" x-on:click="hide()">{{ __($closeRaced === '' ? 'admin.cancel' : 'admin.aic.rq_dismiss') }}</x-bs-admin::button>
            @if ($closeRaced === '')
                <x-bs-admin::button color="primary" wire:click="close" wire:loading.attr="disabled" wire:target="close">
                    <x-bs-admin::icon :name="$closeFailed ? 'ri-refresh' : 'ri-check-double'" :class="$glyph" wire:loading.remove wire:target="close" />
                    <x-bs-admin::icon name="ri-loader-4" class="size-[1.15em] shrink-0 animate-spin motion-reduce:animate-none" wire:loading wire:target="close" />
                    <span wire:loading.remove wire:target="close">{{ __($closeFailed ? 'admin.aic.retry' : 'admin.aic.rq_close') }}</span>
                    <span wire:loading wire:target="close">{{ __('admin.aic.rq_saving') }}</span>
                </x-bs-admin::button>
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
