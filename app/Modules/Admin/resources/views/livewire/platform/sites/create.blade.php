@php
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    // Board 04 «Website nền tảng», section #tao-website (.wn-wz): the six steps, the run, the next things to do.
    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $h2 = 'm-0 text-lead font-semibold leading-[1.4] text-text-strong';
    $why = 'm-0 flex items-start gap-1.5 text-small text-text-muted';
    $whyIcon = 'mt-0.5 size-4 shrink-0';
    $lab = 'mb-1.5 flex flex-wrap items-center gap-1.5 text-small font-semibold leading-[1.45] text-text-strong';
    $req = '<span class="font-bold text-danger-text" aria-hidden="true">*</span>';
    // .wn-opt: one choice as a row (icon, name, a line under it); chosen = the accent edge on a light accent fill
    $opt = 'flex min-h-14 w-full cursor-pointer items-start gap-2.5 rounded-md border bg-surface px-3.5 py-3 text-start text-body text-text transition-colors';
    // the chosen look and the plain one, as x-bs-admin::choice-cards draws them
    $optOn = 'border-primary-text bg-[color-mix(in_srgb,var(--color-primary-text)_6%,var(--color-surface))] shadow-[inset_0_0_0_1px_var(--color-primary-text)]';
    $optOff = 'border-border-input hover:bg-surface-hover';
    $optIcon = 'size-[calc(1.25rem+var(--user-text-boost))] shrink-0 text-primary-text';
    $optName = 'block font-semibold text-text-strong [overflow-wrap:anywhere]';
    $optSub = 'block text-small text-text-muted';
    // ← → ↑ ↓ move between the choices of a group (as x-bs-admin::choice-cards does)
    $arrows = 'x-data="{ step(d) { const all = [...$el.querySelectorAll(\'[role=radio]\')], i = all.indexOf(document.activeElement); all[(i + d + all.length) % all.length]?.focus(); } }" x-on:keydown.right.prevent="step(1)" x-on:keydown.down.prevent="step(1)" x-on:keydown.left.prevent="step(-1)" x-on:keydown.up.prevent="step(-1)"';
    $labels = array_map(fn (int $i): string => __('admin.psites.wz_step_'.$i), range(1, 6));
    $running = $stopped !== null;
    $host = fn (): string => mb_strtolower(trim($sub)).'.'.$base;
    $planName = function (?int $id) use (&$planNames): string {
        $plan = $id === null ? null : $planNames->get($id);
        if ($plan === null) {
            return __('admin.customers_no_plan');
        }

        return $plan->is_active ? $plan->name : __('admin.customers_plan_legacy', ['plan' => $plan->name]);
    };
@endphp
<div class="@container/wn flex w-full max-w-[47.5rem] flex-col gap-4" id="tao-website"
     x-data="{ focusFirst() { setTimeout(() => { const t = $el.querySelector('[aria-invalid=true], [data-wz-err]'); t?.focus(); }, 30); },
               focusStep() { setTimeout(() => { const t = $el.querySelector('[data-wz-focus]'); t?.focus(); t?.scrollIntoView({ block: 'nearest' }); }, 30); } }"
     x-on:wz-invalid.window="focusFirst()" x-on:wz-step.window="focusStep()">
    <div>
        <a href="{{ route('platform.sites.index') }}" wire:navigate
           class="inline-flex min-h-hit items-center gap-1 rounded pe-2 text-body font-medium text-primary-text hover:underline">
            <x-bs-admin::icon name="ri-arrow-left-s" class="size-5" />{{ __('admin.psites.back') }}
        </a>
    </div>

    <div>
        <h1 id="wn-wz-t" class="m-0 text-[calc(1.125rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong [overflow-wrap:anywhere]">{{ __('admin.psites.wz_title') }}</h1>
        <p class="m-0 mt-1 max-w-[72ch] text-body text-text-muted [text-wrap:pretty]">
            @if (! $canManage)
                {{ __('admin.psites.wz_step_text', ['n' => 1, 'label' => $labels[0]]) }}
            @elseif ($done !== null)
                {{ __('admin.psites.wz_done_text') }}
            @elseif ($running)
                {{ __('admin.psites.wz_running_text') }}
            @else
                <span wire:loading.remove wire:target="createSite">{{ __('admin.psites.wz_step_text', ['n' => $step, 'label' => $labels[$step - 1]]) }}</span>
                <span wire:loading wire:target="createSite">{{ __('admin.psites.wz_running_text') }}</span>
            @endif
        </p>
    </div>

    @if (! $canManage)
        {{-- the board's locked card (.wn-empty): a member who may only look --}}
        <div class="{{ $card }}" data-state="noperm">
            <div class="flex flex-col items-start gap-3 px-4 py-5">
                <h2 class="{{ $h2 }}">{{ __('admin.psites.wz_locked_title') }}</h2>
                <p class="m-0 max-w-[62ch] text-body [text-wrap:pretty]">{{ $lockedWhy }}</p>
                <x-bs-admin::button variant="outline" color="secondary" :href="route('platform.sites.index')">{{ __('admin.psites.wz_back_list') }}</x-bs-admin::button>
            </div>
        </div>
    @elseif ($done !== null)
        <div class="{{ $card }}">
            <div class="flex flex-col gap-3 p-4">
                <x-bs-admin::alert color="success" icon="ri-checkbox-circle" role="status" tabindex="-1" data-wz-focus>
                    @if ($done['invite'] === 'sent')
                        {{ __('admin.psites.wz_done_invited', ['name' => $done['name'], 'host' => $done['host'], 'email' => $done['email']]) }}
                    @else
                        {{ __('admin.psites.wz_done', ['name' => $done['name'], 'host' => $done['host']]) }}
                    @endif
                </x-bs-admin::alert>
                @if ($done['invite'] === 'failed')
                    {{-- the website stands; the invitation could not be handed to the mail queue --}}
                    <x-bs-admin::alert color="warning" icon="ri-error-warning" role="alert">
                        {{ __('admin.psites.wz_invite_failed', ['email' => $done['email']]) }}
                    </x-bs-admin::alert>
                @endif
                <h2 class="{{ $h2 }}">{{ __('admin.psites.wz_next_h') }}</h2>
                <div class="grid grid-cols-1 gap-2 @min-[43.75rem]/wn:grid-cols-3">
                    <a href="{{ route('platform.sites.show', $done['ulid']) }}" wire:navigate class="{{ $opt }} {{ $optOff }}">
                        <x-bs-admin::icon name="ri-window" class="{{ $optIcon }}" />
                        <span><b class="{{ $optName }}">{{ __('admin.psites.wz_done_open') }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_done_open_sub') }}</span></span>
                    </a>
                    <a href="{{ route('platform.sites.show', ['ulid' => $done['ulid'], 'tab' => 'ten-mien']) }}" wire:navigate class="{{ $opt }} {{ $optOff }}">
                        <x-bs-admin::icon name="ri-global" class="{{ $optIcon }}" />
                        <span><b class="{{ $optName }}">{{ __('admin.psites.wz_done_domain') }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_done_domain_sub') }}</span></span>
                    </a>
                    <button type="button" class="{{ $opt }} {{ $optOff }}" wire:click="again">
                        <x-bs-admin::icon name="ri-add" class="{{ $optIcon }}" />
                        <span><b class="{{ $optName }}">{{ __('admin.psites.wz_done_again') }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_done_again_sub') }}</span></span>
                    </button>
                </div>
            </div>
        </div>
    @else

        @if ($running)
            {{-- a run that stopped midway: what is done, where it stopped, and «Thử lại» --}}
            <div class="{{ $card }}">
                <div class="flex flex-col gap-3 p-4">
                    <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ __('admin.psites.wz_run_stopped') }}</h2>
                    <div wire:loading.remove wire:target="retry">@include('admin::livewire.platform.sites.partials.wz-run', ['live' => false])</div>
                    <div wire:loading.block wire:target="retry">@include('admin::livewire.platform.sites.partials.wz-run', ['live' => true])</div>
                    <x-bs-admin::alert color="danger" icon="ri-close-circle" wire:loading.remove wire:target="retry">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span class="flex-[1_1_16.25rem]">{{ $stopped['message'] }}</span>
                            <x-bs-admin::button size="sm" color="primary" wire:click="retry" wire:loading.attr="disabled" wire:target="retry">
                                <x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.psites.wz_retry') }}
                            </x-bs-admin::button>
                        </div>
                    </x-bs-admin::alert>
                </div>
            </div>
        @else
            @if ($draftAt !== null)
                <x-bs-admin::alert color="info" icon="ri-draft" role="status" wire:loading.remove wire:target="createSite">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <span class="flex-[1_1_15rem]">{{ __('admin.psites.wz_draft', ['at' => $draftAt]) }}</span>
                        <x-bs-admin::button size="sm" color="primary" wire:click="useDraft">{{ __('admin.psites.wz_draft_use') }}</x-bs-admin::button>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="dropDraft">{{ __('admin.psites.wz_draft_drop') }}</x-bs-admin::button>
                    </div>
                </x-bs-admin::alert>
            @endif

            {{-- while «Tạo website» works: the run's lines (ProvisionSite runs within this one request) --}}
            <div class="{{ $card }}" wire:loading.block wire:target="createSite">
                <div class="flex flex-col gap-3 p-4">
                    <h2 class="{{ $h2 }}">{{ __('admin.psites.wz_run_title') }}</h2>
                    @include('admin::livewire.platform.sites.partials.wz-run', ['live' => true])
                </div>
            </div>

            <div class="flex flex-col gap-4" wire:loading.remove wire:target="createSite">
                <ol class="m-0 flex list-none flex-wrap gap-1.5 p-0" aria-label="{{ __('admin.psites.wz_steps') }}">
                    @foreach ($labels as $i => $label)
                        @php $n = $i + 1; $cur = $n === $step; $past = $n < $step; @endphp
                        <li aria-current="{{ $cur ? 'step' : 'false' }}" data-done="{{ $past ? '1' : '0' }}" @class([
                            'inline-flex min-h-8 items-center gap-1.5 whitespace-nowrap rounded-2xl px-2.5 text-small',
                            'bg-primary font-semibold text-on-primary' => $cur,
                            'bg-[color-mix(in_srgb,var(--color-success-base)_12%,var(--color-surface))] text-success-text' => $past,
                            'bg-surface-hover text-text-muted' => ! $cur && ! $past,
                        ])>
                            <x-bs-admin::icon :name="$past ? 'ri-check' : 'ri-number-'.$n" class="size-[1em] shrink-0" />
                            <span @class(['@max-[37.49rem]/wn:sr-only' => ! $cur])>{{ $label }}</span>
                        </li>
                    @endforeach
                </ol>

                <div class="{{ $card }}">
                    <div class="flex flex-col gap-3 p-4">
                        @if ($step === 1)
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ __('admin.psites.wz_kh_h') }}</h2>
                            {{-- only the choices the member may make: an existing customer (platform.tenants.view), a new one (platform.billing.manage) --}}
                            <div role="radiogroup" aria-label="{{ $labels[0] }}" class="grid grid-cols-1 gap-2 @min-[35rem]/wn:grid-cols-2" {!! $arrows !!}>
                                @if ($canPick)
                                    <button type="button" role="radio" class="{{ $opt }} {{ ($khMode === 'old') ? $optOn : $optOff }}" aria-checked="{{ $khMode === 'old' ? 'true' : 'false' }}" wire:click="pickMode('old')">
                                        <x-bs-admin::icon name="ri-building-2" class="{{ $optIcon }}" />
                                        <span><b class="{{ $optName }}">{{ __('admin.psites.wz_kh_old') }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_kh_old_sub') }}</span></span>
                                    </button>
                                @endif
                                @if ($canNew)
                                    <button type="button" role="radio" class="{{ $opt }} {{ ($khMode === 'new') ? $optOn : $optOff }}" aria-checked="{{ $khMode === 'new' ? 'true' : 'false' }}" wire:click="pickMode('new')">
                                        <x-bs-admin::icon name="ri-user-add" class="{{ $optIcon }}" />
                                        <span><b class="{{ $optName }}">{{ __('admin.psites.wz_kh_new') }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_kh_new_sub') }}</span></span>
                                    </button>
                                @endif
                            </div>

                            @if ($khMode === 'old')
                                <x-bs-admin::search :label="__('admin.psites.wz_kh_search')" :placeholder="__('admin.psites.wz_kh_search_ph')" wire:model.live.debounce.300ms="khQ" />
                                @if ($customers === [])
                                    <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="{{ $whyIcon }}" /><span>{{ __('admin.psites.wz_kh_none') }}</span></p>
                                @else
                                    <div role="radiogroup" aria-label="{{ __('admin.psites.wz_kh_pick') }}" @if (isset($wzErr['kh'])) aria-invalid="true" aria-describedby="wn-kh-e" @endif
                                         class="flex max-h-[17.5rem] flex-col overflow-auto rounded-md border border-border" {!! $arrows !!}>
                                        @foreach ($customers as $c)
                                            @php $sel = $kh === $c['ulid']; @endphp
                                            <button type="button" role="radio" aria-checked="{{ $sel ? 'true' : 'false' }}" wire:key="wz-kh-{{ $c['ulid'] }}" wire:click="pickCustomer({{ Js::from($c['ulid']) }})"
                                                    @class([
                                                        'flex min-h-12 shrink-0 cursor-pointer items-center gap-2.5 border-0 border-b border-border bg-transparent px-3 py-1.5 text-start text-body text-text-strong last:border-b-0 hover:bg-surface-hover',
                                                        'bg-[color-mix(in_srgb,var(--color-primary-text)_6%,var(--color-surface))] font-semibold' => $sel,
                                                    ])>
                                                <span class="min-w-0 flex-auto [overflow-wrap:anywhere]">{{ $c['name'] }}<span class="block text-small font-normal text-text-muted">{{ $c['plan'] === null || ! $planNames->has($c['plan']) ? __('admin.psites.wz_kh_row_none', ['n' => $num($c['sites'])]) : __('admin.psites.wz_kh_row', ['plan' => $planName($c['plan']), 'n' => $num($c['sites'])]) }}</span></span>
                                                @if ($sel)
                                                    <x-bs-admin::icon name="ri-check" class="size-5 shrink-0 text-primary-text" />
                                                @endif
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                                @if (isset($wzErr['kh']))
                                    <x-bs-admin::field-error id="wn-kh-e" tabindex="-1" data-wz-err>{{ $wzErr['kh'] }}</x-bs-admin::field-error>
                                @elseif ($full !== null)
                                    <p class="{{ $why }} text-warning-text"><x-bs-admin::icon name="ri-error-warning" class="{{ $whyIcon }}" /><span>{{ $full }}</span></p>
                                @endif
                            @else
                                <div class="grid grid-cols-1 gap-4 @min-[32.5rem]/wn:grid-cols-2">
                                    <div>
                                        <label class="{{ $lab }}" for="wn-nk">{{ __('admin.psites.wz_new_name') }} {!! $req !!}</label>
                                        <input id="wn-nk" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" wire:model="newName" maxlength="255" placeholder="{{ __('admin.psites.wz_new_name_ph') }}"
                                               aria-invalid="{{ isset($wzErr['newName']) ? 'true' : 'false' }}" @if (isset($wzErr['newName'])) aria-describedby="wn-nk-e" @endif aria-required="true">
                                        @if (isset($wzErr['newName']))
                                            <x-bs-admin::field-error id="wn-nk-e" class="mt-1.5">{{ $wzErr['newName'] }}</x-bs-admin::field-error>
                                        @endif
                                    </div>
                                    <div>
                                        <label class="{{ $lab }}" for="wn-np">{{ __('admin.psites.wz_phone') }}</label>
                                        <input id="wn-np" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" type="tel" inputmode="tel" wire:model="newPhone" maxlength="40" placeholder="0901 234 567"
                                               aria-invalid="{{ isset($wzErr['newPhone']) ? 'true' : 'false' }}" @if (isset($wzErr['newPhone'])) aria-describedby="wn-np-e" @endif>
                                        @if (isset($wzErr['newPhone']))
                                            <x-bs-admin::field-error id="wn-np-e" class="mt-1.5">{{ $wzErr['newPhone'] }}</x-bs-admin::field-error>
                                        @endif
                                    </div>
                                </div>
                                <div class="{{ $lab }} mb-0" id="wn-npl">{{ __('admin.psites.wz_plan') }} {!! $req !!}</div>
                                <div role="radiogroup" aria-labelledby="wn-npl" class="grid grid-cols-1 gap-2 @min-[35rem]/wn:grid-cols-2" {!! $arrows !!}>
                                    @foreach ($plans as $p)
                                        @php
                                            $price = $p['free'] || $p['price'] === 0 ? __('admin.psites.wz_plan_free')
                                                : ($p['price'] === null ? null : __('admin.psites.wz_plan_price', ['price' => $num($p['price'])]));
                                            $line = implode(' · ', array_filter([$price, __('admin.psites.wz_plan_sites', ['n' => $num($p['sites'])])]));
                                        @endphp
                                        <button type="button" role="radio" class="{{ $opt }} {{ ($newPlan === $p['key']) ? $optOn : $optOff }}" aria-checked="{{ $newPlan === $p['key'] ? 'true' : 'false' }}" wire:key="wz-plan-{{ $p['key'] }}" wire:click="pickPlan({{ Js::from($p['key']) }})">
                                            <span><b class="{{ $optName }}">{{ $p['name'] }}</b><span class="{{ $optSub }}">{{ $line }}</span></span>
                                        </button>
                                    @endforeach
                                </div>
                                @if (isset($wzErr['newPlan']))
                                    <x-bs-admin::field-error tabindex="-1" data-wz-err>{{ $wzErr['newPlan'] }}</x-bs-admin::field-error>
                                @endif
                            @endif
                        @elseif ($step === 2)
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ $labels[1] }}</h2>
                            <div role="radiogroup" aria-label="{{ $labels[1] }}" class="grid grid-cols-1 gap-2" {!! $arrows !!}>
                                @foreach ($types as $t)
                                    <button type="button" role="radio" class="{{ $opt }} {{ ($type === $t['key']) ? $optOn : $optOff }}" aria-checked="{{ $type === $t['key'] ? 'true' : 'false' }}" wire:key="wz-type-{{ $t['key'] }}" wire:click="pickType({{ Js::from($t['key']) }})">
                                        <x-bs-admin::icon name="ri-building" class="{{ $optIcon }}" />
                                        <span><b class="{{ $optName }}">{{ $t['name'] }}</b><span class="{{ $optSub }}">{{ __('admin.psites.wz_type_desc') }}</span></span>
                                    </button>
                                @endforeach
                            </div>
                            <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="{{ $whyIcon }}" /><span>{{ __('admin.psites.wz_type_why') }}</span></p>
                        @elseif ($step === 3)
                            @php
                                $subShown = $subError === null ? null : __($subError[0], $subError[1]);
                                $subOk = trim($sub) !== '' && $subError === null;
                            @endphp
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ __('admin.psites.wz_name_h') }}</h2>
                            <div>
                                <label class="{{ $lab }}" for="wn-name">{{ __('admin.psites.wz_name') }} {!! $req !!}</label>
                                <input id="wn-name" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" wire:model.live.debounce.400ms="name" maxlength="255" placeholder="{{ __('admin.psites.wz_name_ph') }}"
                                       aria-invalid="{{ isset($wzErr['name']) ? 'true' : 'false' }}" @if (isset($wzErr['name'])) aria-describedby="wn-name-e" @endif aria-required="true">
                                @if (isset($wzErr['name']))
                                    <x-bs-admin::field-error id="wn-name-e" class="mt-1.5">{{ $wzErr['name'] }}</x-bs-admin::field-error>
                                @endif
                            </div>
                            <div>
                                <label class="{{ $lab }}" for="wn-sub">{{ __('admin.psites.wz_sub') }} {!! $req !!}</label>
                                <div @class(['flex min-w-0 items-center rounded border bg-surface focus-ring-within transition-colors focus-within:border-primary-text',
                                        'border-danger-text' => $subShown !== null, 'border-border-input' => $subShown === null])>
                                    <input id="wn-sub" wire:model.live.debounce.400ms="sub" maxlength="63" autocapitalize="off" spellcheck="false" autocomplete="off" placeholder="{{ __('admin.psites.wz_sub_ph') }}"
                                           aria-invalid="{{ $subShown !== null ? 'true' : 'false' }}" aria-describedby="wn-sub-h wn-sub-hint" aria-required="true"
                                           class="field min-w-0 flex-auto border-0 bg-transparent px-3 text-text-strong outline-0 placeholder:text-placeholder focus:outline-0 focus-visible:outline-0">
                                    <span class="min-w-0 shrink px-3 text-text-muted [overflow-wrap:anywhere]">.{{ $base }}</span>
                                </div>
                                @if ($subOk)
                                    <p id="wn-sub-h" class="m-0 mt-1.5 flex items-start gap-1.5 text-small text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" class="{{ $whyIcon }}" />{{ __('admin.psites.wz_sub_ok', ['host' => $host()]) }}</p>
                                @elseif ($subShown !== null)
                                    <x-bs-admin::field-error id="wn-sub-h" class="mt-1.5" role="status">{{ $subShown }}</x-bs-admin::field-error>
                                @endif
                                <p id="wn-sub-hint" class="m-0 mt-1.5 text-small text-text-muted">{{ __('admin.psites.wz_sub_hint') }}</p>
                                {{-- the address is free: read out as it is typed (the line above shows it) --}}
                                <x-bs-admin::sr-live>{{ $subOk ? __('admin.psites.wz_sub_ok', ['host' => $host()]) : '' }}</x-bs-admin::sr-live>
                            </div>
                        @elseif ($step === 4)
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ __('admin.psites.wz_lang_h') }}</h2>
                            <div role="radiogroup" aria-label="{{ __('admin.psites.wz_lang_h') }}" class="grid grid-cols-1 gap-2 @min-[35rem]/wn:grid-cols-2" {!! $arrows !!}>
                                @foreach ($langs as $code => $langName)
                                    <button type="button" role="radio" class="{{ $opt }} {{ ($lang === $code) ? $optOn : $optOff }}" aria-checked="{{ $lang === $code ? 'true' : 'false' }}" wire:key="wz-lang-{{ $code }}" wire:click="pickLang({{ Js::from($code) }})">
                                        <span><b class="{{ $optName }}" lang="{{ $code }}">{{ $langName }}</b><span class="{{ $optSub }}">{{ strtoupper($code) }}</span></span>
                                    </button>
                                @endforeach
                            </div>
                            <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="{{ $whyIcon }}" /><span>{{ __('admin.psites.wz_lang_why') }}</span></p>
                        @elseif ($step === 5)
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ $labels[4] }}</h2>
                            <div class="grid grid-cols-1 gap-4 @min-[32.5rem]/wn:grid-cols-2">
                                <div>
                                    <label class="{{ $lab }}" for="wn-em">{{ __('admin.psites.wz_email') }} {!! $req !!}</label>
                                    <input id="wn-em" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" type="email" inputmode="email" autocapitalize="off" maxlength="254" wire:model.blur="email" placeholder="{{ __('admin.psites.wz_email_ph') }}"
                                           aria-invalid="{{ isset($wzErr['email']) ? 'true' : 'false' }}" @if (isset($wzErr['email'])) aria-describedby="wn-em-e" @endif aria-required="true">
                                    @if (isset($wzErr['email']))
                                        <x-bs-admin::field-error id="wn-em-e" class="mt-1.5">{{ $wzErr['email'] }}</x-bs-admin::field-error>
                                    @endif
                                </div>
                                <div>
                                    <label class="{{ $lab }}" for="wn-on">{{ __('admin.psites.wz_owner_name') }}</label>
                                    <input id="wn-on" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" wire:model="ownerName" maxlength="255" placeholder="{{ __('admin.psites.wz_owner_name_ph') }}">
                                </div>
                            </div>
                            <p class="{{ $why }}"><x-bs-admin::icon name="ri-mail-send" class="{{ $whyIcon }}" /><span>{{ __('admin.psites.wz_owner_why') }}</span></p>
                        @else
                            @php
                                $chosenPlan = collect($plans)->firstWhere('key', $newPlan);
                                $rows = [
                                    [$labels[0], $khMode === 'new'
                                        ? __('admin.psites.wz_rv_new', ['name' => trim($newName), 'plan' => $chosenPlan['name'] ?? '—'])
                                        : ($customer === null ? '—' : ($customer->plan_id === null || ! $planNames->has($customer->plan_id) ? $customer->name.' · '.__('admin.customers_no_plan') : __('admin.psites.wz_rv_old', ['name' => $customer->name, 'plan' => $planName($customer->plan_id)]))), 1],
                                    [$labels[1], collect($types)->firstWhere('key', $type)['name'] ?? $type, 2],
                                    [__('admin.psites.wz_name'), trim($name), 3],
                                    [__('admin.psites.wz_rv_address'), $host(), 3],
                                    [__('admin.psites.wz_lang_h'), $langs[$lang] ?? $lang, 4],
                                    [$labels[4], trim($email).(trim($ownerName) !== '' ? ' · '.trim($ownerName) : ''), 5],
                                ];
                            @endphp
                            <h2 class="{{ $h2 }}" tabindex="-1" data-wz-focus>{{ __('admin.psites.wz_review_h') }}</h2>
                            <div>
                                @foreach ($rows as [$k, $v, $to])
                                    <div class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 border-b border-border py-2.5 last:border-b-0 @min-[30rem]/wn:grid-cols-[minmax(0,10.625rem)_minmax(0,1fr)_auto]">
                                        <span class="col-span-full text-text-muted @min-[30rem]/wn:col-span-1">{{ $k }}</span>
                                        <span class="text-text-strong [overflow-wrap:anywhere]">{{ $v }}</span>
                                        <x-bs-admin::button size="sm" variant="ghost" color="primary" wire:click="edit({{ $to }})" :aria-label="__('admin.psites.wz_edit_aria', ['what' => mb_strtolower($k)])">{{ __('admin.psites.wz_edit') }}</x-bs-admin::button>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                {{-- .wn-wf: leave (the draft is kept) on the left, back and next on the right; stuck to the bottom. Its height
                     is kept in --bulk-bar-h on the page root (as the list's selection bar does), so a field that focus
                     scrolls to stays clear of it (WCAG 2.4.11) --}}
                <div x-data="{ ro: null, sync() { document.documentElement.style.setProperty('--bulk-bar-h', this.$root.offsetHeight + 'px') }, init() { this.ro = new ResizeObserver(() => this.sync()); this.ro.observe(this.$root) }, destroy() { this.ro?.disconnect(); document.documentElement.style.removeProperty('--bulk-bar-h') } }"
                     class="sticky bottom-0 z-[5] flex flex-wrap justify-between gap-2 bg-bg py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    <div class="flex flex-wrap gap-2 @max-[29.99rem]/wn:flex-[1_1_100%] @max-[29.99rem]/wn:[&>*]:flex-auto">
                        <x-bs-admin::button variant="outline" color="secondary" :href="route('platform.sites.index')">{{ __('admin.psites.wz_exit') }}</x-bs-admin::button>
                    </div>
                    <div class="flex flex-wrap gap-2 @max-[29.99rem]/wn:flex-[1_1_100%] @max-[29.99rem]/wn:[&>*]:flex-auto">
                        @if ($step > 1)
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="back">
                                <x-bs-admin::icon name="ri-arrow-left" class="size-4" />{{ __('admin.psites.wz_prev') }}
                            </x-bs-admin::button>
                        @endif
                        @if ($step === 6)
                            <x-bs-admin::button color="primary" wire:click="createSite" wire:loading.attr="disabled" wire:target="createSite">
                                {{ __('admin.psites.wz_add') }}<x-bs-admin::icon name="ri-check" class="size-4" />
                            </x-bs-admin::button>
                        @else
                            <x-bs-admin::button color="primary" wire:click="next">
                                {{ __('admin.psites.wz_next') }}<x-bs-admin::icon name="ri-arrow-right" class="size-4" />
                            </x-bs-admin::button>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>
