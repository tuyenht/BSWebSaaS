{{-- «Sửa nhà cung cấp» and the question before a pause stops AI. The key typed here
     stays in the browser until «Thêm khoá» sends it once; the field is emptied as it leaves
     and gets the key back when it was refused or never arrived. «Lưu» and «Kiểm tra
     kết nối» send a key still in the field first, after the one on its way, and stop when one is refused; the two fields
     take nothing new meanwhile. Escape or a press beside the dialog does not close it while a key typed or
     added in it waits for «Lưu» (stray()): a vendor shows a new key once. «Hủy» and ✕ do. An answer to an earlier test is
     hidden from the start of a new one (stale), and stays so when that one fails. A refused save puts the focus in the
     first field to correct (toWrong()), which may be out of sight. --}}
@php
    $lab = 'text-body font-medium text-text-strong';
    $hint = 'm-0 text-small text-text-muted [overflow-wrap:anywhere]';
    $runs = ($pvSeen['status'] ?? '') === 'active';
    $lastOn = count(array_filter($pvKeys, fn (array $key): bool => $key['on'])) === 1;
    $writes = 'saveProvider,editProvider,addKey,switchKey,dropKey,testDraft,dropDraft';
@endphp
<div x-data="{ label: '', secret: '', busy: false, sending: null, stale: false,
        stray() { const e = window.event; return (this.secret.trim() !== '' || $wire.pvKeys.some((key) => key.added)) && (e?.type === 'keydown' || (e?.type === 'click' && ! e.target.closest('[role=dialog]'))); },
        add() { if (this.sending) { return this.sending.then((ok) => ok ? this.add() : ok); } const key = this.secret, label = this.label; if (key.trim() === '') { return Promise.resolve(true); } this.secret = '';
            const back = () => { if ($wire.pvOpen) { this.secret ||= key; } };
            return this.sending = $wire.addKey(label, key).then((ok) => { if (! ok) { back(); } else if (this.label === label) { this.label = ''; } return ok; }, (e) => { back(); throw e; }).finally(() => { this.sending = null; }); },
        press() { if (! this.busy && ! this.sending) { this.add().then(() => this.toKey()); } },
        toWrong() { this.$nextTick(() => ['ai-p-name', 'ai-p-cap'].map((id) => document.getElementById(id)).find((field) => field?.matches('[aria-invalid=true]'))?.focus()); },
        toKey() { this.$nextTick(() => document.getElementById('ai-p-key')?.focus()); },
        async withKey(method) { if (this.busy) { return; } this.busy = true; try { if (await this.add()) { if (method === 'testDraft') { this.stale = true; } await $wire[method](); if (method === 'testDraft') { this.stale = false; } else { this.toWrong(); } } else { this.toKey(); } } finally { this.busy = false; } } }"
     x-effect="if (! $wire.pvOpen) { label = ''; secret = ''; }">
<x-bs-admin::modal model="pvOpen" size="wide" dismiss="dropDraft" hold="stray()" wire:loading.attr="aria-busy" wire:target="{{ $writes }}"
    :title="__('admin.aic.pv_title', ['name' => $pvSeen['name'] ?? ''])" :subtitle="__('admin.aic.pv_sub')" :close-label="__('admin.aic.pv_close')">
    <div class="flex flex-col gap-1.5">
        <label for="ai-p-name" class="{{ $lab }}">{{ __('admin.aic.pv_name') }} <span class="text-danger-text" aria-hidden="true">*</span></label>
        <x-bs-admin::input id="ai-p-name" wire:model="pvName" maxlength="100" placeholder="Anthropic" autofocus autocomplete="off" aria-required="true" />
    </div>

    <div class="flex flex-col gap-2" role="group" aria-labelledby="ai-p-keys">
        <span id="ai-p-keys" class="{{ $lab }}">{{ __('admin.aic.pv_keys', ['n' => count($pvKeys)]) }} <span class="text-danger-text" aria-hidden="true">*</span></span>
        @if ($pvKeys !== [])
            <ul class="m-0 flex list-none flex-col gap-1.5 p-0">
                @foreach ($pvKeys as $key)
                    @php
                        $keep = $key['on'] && $lastOn;
                        // the server configuration's key is there: the one key just added may go
                        $stays = $keep && ! ($pvServerKey && count($pvKeys) === 1);
                    @endphp
                    <li wire:key="ai-key-{{ $key['ulid'] }}" class="flex flex-wrap items-center gap-2 rounded border border-border px-3 py-2">
                        <x-bs-admin::icon name="ri-key-2" class="size-[1.15em] shrink-0 text-text-muted" />
                        <div class="min-w-0 flex-[1_1_11rem]">
                            <b class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $key['label'] }}</b>
                            <span class="block text-small text-text-muted">…{{ $key['last4'] }} · @if (! $key['checked']){{ __('admin.aic.pv_key_unchecked') }} · @endif{{ __('admin.aic.pv_key_hidden') }}</span>
                        </div>
                        <x-bs-admin::badge :color="$key['on'] ? 'success' : 'secondary'" soft pill>{{ __($key['on'] ? 'admin.aic.pv_key_on' : 'admin.aic.pv_key_off') }}</x-bs-admin::badge>
                        <div class="flex gap-1.5">
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$keep" :aria-describedby="$keep && ! $pvServerKey ? 'ai-p-keep' : null" wire:click="switchKey('{{ $key['ulid'] }}', {{ $key['on'] ? 'false' : 'true' }})"
                                :aria-label="__($key['on'] ? 'admin.aic.pv_key_turn_off_aria' : 'admin.aic.pv_key_turn_on_aria', ['name' => $key['label']])">{{ __($key['on'] ? 'admin.aic.pv_key_turn_off' : 'admin.aic.pv_turn_on') }}</x-bs-admin::button>
                            <x-bs-admin::button size="sm" variant="outline" color="secondary" :disabled="$stays" :aria-describedby="$stays && ! $pvServerKey ? 'ai-p-keep' : null" wire:click="dropKey('{{ $key['ulid'] }}')" x-on:click="$nextTick(() => document.getElementById('ai-p-kl')?.focus())"
                                :aria-label="__('admin.aic.pv_key_delete_aria', ['name' => $key['label']])">{{ __('admin.aic.pv_key_delete') }}</x-bs-admin::button>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($lastOn && ! $pvServerKey)
                <p id="ai-p-keep" class="{{ $hint }}">{{ __('admin.aic.pv_last_key_hint') }}</p>
            @elseif (count(array_filter($pvKeys, fn (array $key): bool => $key['on'])) > 1)
                <p class="{{ $hint }}">{{ __('admin.aic.pv_key_order') }}</p>
            @endif
        @endif
        @if ($pvServerKey && $runs)
            <p class="{{ $hint }}">{{ __('admin.aic.pv_server_key', ['name' => $pvSeen['name'] ?? '']) }}</p>
        @endif
        <div class="grid grid-cols-1 gap-3 min-[600px]:grid-cols-2">
            <div class="flex flex-col gap-1.5">
                <label for="ai-p-kl" class="{{ $lab }}">{{ __('admin.aic.pv_key_name') }}</label>
                <x-bs-admin::input id="ai-p-kl" x-model="label" x-bind:readonly="busy || sending !== null" maxlength="80" autocomplete="off" :placeholder="__('admin.aic.pv_key_name_ph')" />
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="ai-p-key" class="{{ $lab }}">{{ __('admin.aic.pv_key_new') }}</label>
                <x-bs-admin::input id="ai-p-key" type="password" x-model="secret" x-on:keydown.enter.prevent="press()" x-bind:readonly="busy || sending !== null" autocomplete="new-password" :placeholder="__('admin.aic.pv_key_ph')"
                    :aria-invalid="$errors->has('pvNewKey') ? 'true' : null" :aria-describedby="$errors->has('pvNewKey') ? 'ai-p-key-error' : null" />
                @error('pvNewKey')
                    <x-bs-admin::field-error id="ai-p-key-error">{{ $message }}</x-bs-admin::field-error>
                @enderror
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <x-bs-admin::button size="sm" variant="outline" color="secondary" x-on:click="press()" x-bind:disabled="busy || secret.trim() === ''" wire:loading.attr="aria-busy" wire:target="addKey"><x-bs-admin::icon name="ri-add" class="size-[1.15em] shrink-0" />{{ __('admin.aic.pv_key_add') }}</x-bs-admin::button>
            <span class="{{ $hint }} min-w-0 flex-[1_1_15rem]">{{ __('admin.aic.pv_key_hint') }}</span>
        </div>
        @error('pvKeys')
            <x-bs-admin::field-error role="alert">{{ $message }}</x-bs-admin::field-error>
        @enderror
        <x-bs-admin::alert color="warning" icon="ri-information" role="note">{{ $pvOrg === '' ? __('admin.aic.pv_one_org_unnamed') : __('admin.aic.pv_one_org', ['org' => $pvOrg]) }}</x-bs-admin::alert>
    </div>

    <div class="flex flex-col gap-1.5">
        <label for="ai-p-cap" class="{{ $lab }}">{{ __('admin.aic.pv_cap') }}</label>
        <x-bs-admin::input id="ai-p-cap" wire:model="pvCeiling" inputmode="decimal" :placeholder="__('admin.aic.pv_cap_example')" autocomplete="off" aria-describedby="ai-p-cap-hint" />
        <p id="ai-p-cap-hint" class="{{ $hint }}">{{ __('admin.aic.pv_cap_hint', ['then' => $atCeiling($catalog->providers->firstWhere('ulid', $pvUlid))]) }}</p>
        {{-- a key added in the dialog ends it: the calls then say whose they are --}}
        @if ($pvCeilingMisses && $pvKeys === [])
            {{-- `typed` changes only as the field is filled or emptied, so the line is not read out at every digit --}}
            <div id="ai-p-cap-misses" x-data="{ typed: false }" x-effect="typed = $wire.pvCeiling.trim() !== ''">
            <div x-show="typed" x-cloak aria-hidden="true"><x-bs-admin::alert color="warning" icon="ri-alert" role="note"><b class="font-semibold">{{ __('admin.aic.pv_cap_misses') }}</b> {{ __('admin.aic.pv_cap_misses_why') }}</x-bs-admin::alert></div>
            <x-bs-admin::sr-live x-text="typed ? {{ Js::from(__('admin.aic.pv_cap_misses').' '.__('admin.aic.pv_cap_misses_why')) }} : ''" />
            </div>
        @endif
    </div>

    <fieldset class="m-0 flex flex-col gap-2 border-0 p-0">
        <legend class="mb-2 p-0 {{ $lab }}">{{ __('admin.aic.pv_data') }}</legend>
        @foreach (['pvNoTrain' => 'no_train', 'pvDpa' => 'dpa'] as $prop => $word)
            <label class="flex cursor-pointer items-start gap-2.5">
                <input type="checkbox" class="tick-box mt-0.5 shrink-0" wire:model="{{ $prop }}" aria-describedby="ai-p-{{ $word }}">
                <span class="min-w-0"><b class="font-semibold text-text-strong">{{ __('admin.aic.pv_'.$word) }}</b><span id="ai-p-{{ $word }}" class="block {{ $hint }}">{{ __('admin.aic.pv_'.$word.'_hint') }}</span></span>
            </label>
        @endforeach
        @php $missing = __($runs ? 'admin.aic.pv_data_running' : 'admin.aic.pv_data_paused', ['name' => $pvSeen['name'] ?? '']); @endphp
        <div x-show="! ($wire.pvNoTrain && $wire.pvDpa)" x-cloak aria-hidden="true"><x-bs-admin::alert color="warning" icon="ri-shield-keyhole" role="note">{{ $missing }}</x-bs-admin::alert></div>
        <x-bs-admin::sr-live x-text="$wire.pvNoTrain && $wire.pvDpa ? '' : {{ Js::from($missing) }}" />
    </fieldset>

    <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="withKey('testDraft')" wire:loading.attr="aria-busy" wire:target="testDraft"><x-bs-admin::icon name="ri-plug" class="size-[1.15em] shrink-0" />{{ __('admin.aic.pv_test_draft') }}</x-bs-admin::button>
        <span class="{{ $hint }} min-w-0 flex-[1_1_15rem]" aria-hidden="true" x-show="! stale">{{ $pvTest }}</span>
        <x-bs-admin::sr-live><span x-show="! stale">{{ $pvTest }}</span></x-bs-admin::sr-live>
    </div>
    @error('pvSave')
        <x-bs-admin::alert color="danger" role="alert">{{ $message }}</x-bs-admin::alert>
    @enderror
    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        @if ($errors->has('pvSave'))
            <x-bs-admin::button color="primary" wire:click="editProvider('{{ $pvUlid }}')" wire:loading.attr="aria-busy" wire:target="editProvider"><x-bs-admin::icon name="ri-refresh" class="size-[1.15em] shrink-0" />{{ __('admin.aic.pv_reopen') }}</x-bs-admin::button>
        @else
            <x-bs-admin::button color="primary" x-on:click="withKey('saveProvider')" wire:loading.attr="aria-busy" wire:target="saveProvider"><x-bs-admin::icon name="ri-check" class="size-[1.15em] shrink-0" />{{ __('admin.save') }}</x-bs-admin::button>
        @endif
    </x-slot:footer>
</x-bs-admin::modal>
</div>

<x-bs-admin::confirm-dialog model="pauseOpen" :title="__('admin.aic.pv_pause_title', ['name' => $pauseName])" icon="ri-pause-circle" danger ok-icon="ri-pause-circle" :ok="__('admin.aic.paused')" confirm="confirmPause" cancel="cancelPause">
    <x-bs-admin::alert color="danger" role="note">{{ trans_choice('admin.aic.pv_pause_stops', max(1, count($pauseJobs)), ['name' => $pauseName, 'n' => count($pauseJobs), 'jobs' => implode(', ', array_map(fn (string $job): string => __('admin.aic.job_'.$job), $pauseJobs))]) }}</x-bs-admin::alert>
</x-bs-admin::confirm-dialog>
