@php
    use App\Modules\Admin\Livewire\IntegrationsSettings;
    use App\Modules\Storefront\Tracking\TrackingProviders;
    use App\Modules\Theme\Chrome\SiteVerification;

    // "Tích hợp & Theo dõi" (design c-integrations-panel): the remarketing banner and tracked events,
    // the tool groups in the board's order (each tool: switch, explanation, and when on its id, load
    // strategy, tag scope, sample share and guide), then the summary column — consent mode, the
    // script weight estimate, «Nâng cao» (server-side switch, server tokens, allowed script hosts)
    // and the security checklist. Placeholders, brand colours and web addresses are examples, brand
    // marks and links, not words to translate.
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $small = 'size-[min(1.5rem,calc(0.75rem+var(--user-text-boost)))] shrink-0';
    $chipIcon = 'size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0';
    $providers = [
        'google' => ['icon' => 'ri-google', 'color' => '#4285f4', 'open' => 'https://search.google.com/search-console', 'create' => 'https://search.google.com/search-console',
            'learn' => 'https://support.google.com/webmasters/answer/9008080'],
        'bing' => ['icon' => 'ri-microsoft', 'color' => 'var(--color-success-text)', 'open' => 'https://www.bing.com/webmasters', 'create' => 'https://www.bing.com/webmasters',
            'learn' => 'https://www.bing.com/webmasters/help/getting-started-checklist-15b8e2a4'],
        'facebook' => ['icon' => 'ri-meta-fill', 'color' => '#0866ff', 'open' => 'https://business.facebook.com/settings/owned-domains', 'create' => '',
            'learn' => 'https://www.facebook.com/business/help/286768115176155'],
    ];
    // per tool: the board's brand mark and its colour
    $marks = [
        'ga4' => ['ri-google-fill', '#e37400'], 'clarity' => ['ri-cursor-fill', 'var(--color-primary-text)'],
        'meta' => ['ri-meta-fill', '#0866ff'], 'gads' => ['ri-google-fill', '#4285f4'], 'tiktok' => ['ri-tiktok-fill', 'var(--color-text-strong)'],
        'zalo' => ['ri-chat-3-fill', '#0068ff'], 'zalo_oa' => ['ri-chat-3-fill', '#0068ff'],
        'tawk' => ['ri-customer-service-2-fill', '#03a84e'], 'gtm' => ['ri-code-box', '#4285f4'], 'webhook' => ['ri-webhook', 'var(--color-warning-text)'], 'pinterest' => ['ri-pinterest-fill', '#e60023'],
        'linkedin' => ['ri-linkedin-box-fill', '#0a66c2'], 'x_ads' => ['ri-twitter-x-fill', 'var(--color-text-strong)'], 'snapchat' => ['ri-snapchat-fill', '#c9a800'],
        'reddit' => ['ri-reddit-fill', '#ff4500'],
    ];
    // where a link from another screen lands (data-jump, resources/js/admin-jump.js)
    $jumps = ['google' => 'google-search-console', 'bing' => 'bing-webmaster', 'facebook' => 'facebook-domain'];
    $groupJumps = ['analytics' => 'tools-analytics', 'ads' => 'tools-ads', 'support' => 'tools-support',
        'verify' => 'site-verification', 'advanced' => 'tools-advanced', 'intl' => 'tools-intl'];
    // the board's groups, in its order; the ones that start folded open one at a time
    $groups = [
        'analytics' => ['icon' => 'ri-line-chart', 'tone' => 'bg-primary-soft text-primary-text', 'fold' => false],
        'ads' => ['icon' => 'ri-advertisement', 'tone' => 'bg-danger-soft text-danger-text', 'fold' => false],
        'support' => ['icon' => 'ri-chat-smile-2', 'tone' => 'bg-success-soft text-success-text', 'fold' => true],
        'verify' => ['icon' => 'ri-verified-badge-line', 'tone' => 'bg-primary-soft text-primary-text', 'fold' => true],
        'advanced' => ['icon' => 'ri-terminal-box', 'tone' => 'bg-primary-soft text-primary-text', 'fold' => true],
        'intl' => ['icon' => 'ri-earth', 'tone' => 'bg-surface-muted text-text-muted', 'fold' => true],
    ];
    $events = ['page_view' => 'ri-eye', 'view_product' => 'ri-shopping-bag', 'search' => 'ri-search', 'add_to_cart' => 'ri-add-circle',
        'contact' => 'ri-phone', 'form' => 'ri-send-plane', 'purchase' => 'ri-shopping-cart-2'];
    $platform = app(\App\Modules\Shared\Support\PlatformBrand::class)->name();
    $tools = $board['tools'];

    $badge = 'inline-flex max-w-full items-center gap-1 rounded-full px-2 py-0.5 text-caption font-bold break-words';
    $warnBox = 'flex items-start gap-2 rounded-md border border-warning-text/25 bg-warning-soft px-3 py-2 text-caption leading-normal text-warning-text';
    $dangerBox = 'flex items-start gap-1.5 rounded-md bg-danger-soft px-2.5 py-2 text-caption leading-normal text-danger-text';
    $callout = 'rounded-md border border-primary-text/20 bg-info-soft px-3 py-2.5 text-caption leading-relaxed text-text';
    $card = 'rounded-md border border-border-strong bg-surface shadow-card';
    $choiceBox = 'rounded-md border border-border bg-surface-muted px-3 py-2.5';
    $choiceTitle = 'mb-2 flex items-center gap-1.5 text-caption font-semibold text-text';
    $choice = 'inline-flex min-h-control cursor-pointer items-center gap-1.5 rounded-md border border-border-strong bg-surface px-3 text-caption font-semibold text-text-muted transition-colors hover:border-primary-text has-[:checked]:border-primary-text/40 has-[:checked]:bg-primary-soft has-[:checked]:text-primary-text has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary-text';
    $infoBtn = 'hit-area inline-flex items-center justify-center rounded text-text-muted hover:text-primary-text';
    $guideLink = 'hit-area inline-flex items-center gap-1.5 rounded text-caption font-semibold text-primary-text underline underline-offset-2';
    // the board's «Gửi sự kiện thử»: the strong rule as its edge, the card fill, accent ink, a faint accent on hover
    $testBtn = 'hit-area inline-flex min-h-control-row items-center gap-1.5 rounded-[5px] border border-border-strong bg-surface px-3 py-1 text-caption font-semibold text-primary-text transition-colors hover:bg-primary-soft disabled:opacity-60';
    $strategyIcons = ['facade' => 'ri-cursor', 'idle' => 'ri-time', 'now' => 'ri-flashlight'];
    $sampleRates = TrackingProviders::SAMPLE_RATES;
@endphp
<x-bs-admin::settings-shell active="integrations" :unsaved="$changes" :invalid="count($errors->keys())" first-error="int-first-error">
    <x-slot:more><x-bs-admin::settings-restore-more :name="__('admin.int.title')" /></x-slot:more>
    <div class="@container/int flex flex-col gap-4"
         x-data="{ open: null, info: null, guide: null }"
         x-on:int-first-error.window="$nextTick(() => {
             const el = $el.querySelector('[aria-invalid=true]');
             if (! el) return;
             const group = el.closest('[data-int-fold]');
             if (group) open = group.dataset.intFold;
             el.closest('details')?.setAttribute('open', '');
             $nextTick(() => el.focus());
         })">
        <x-bs-admin::settings-stamp :stamp="$stamp" />

        <div class="flex flex-col gap-5 @min-[51.25rem]/int:flex-row @min-[51.25rem]/int:items-start">
            {{-- main column --}}
            <div class="flex min-w-0 flex-1 flex-col gap-4">
                @if ($paused)
                    {{-- board c-integrations-panel: the plan lacks the tools. While the platform invites upgrades: «Xem gói nâng cấp» for who handles the website's payments, a line saying whom to ask for anyone else (the rule of every plan lock, UpgradeInvitation). --}}
                    <x-bs-admin::alert color="warning" role="status" data-state="plan-paused">
                        <div class="flex flex-wrap items-start gap-x-3 gap-y-2">
                            <x-bs-admin::icon name="ri-lock-2" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                            <span class="min-w-0 flex-[1_1_260px] leading-normal [overflow-wrap:anywhere]">
                                <b>{{ __('admin.int.paused_title') }}</b> {{ __('admin.int.paused_text') }}
                                @if ($planAsk)
                                    <span data-plan-ask>{{ __('admin.int.paused_ask') }}</span>
                                @endif
                            </span>
                            @if ($planOffer)
                                <x-bs-admin::plan-lock tone="primary" icon="ri-vip-crown" :offer="true" />
                            @endif
                        </div>
                    </x-bs-admin::alert>
                @endif

                {{-- remarketing explainer --}}
                <div class="rounded-md bg-primary px-5 py-4.5 text-on-primary shadow-card">
                    <div class="mb-3 flex items-center gap-2.5">
                        <x-bs-admin::icon name="ri-radar" class="size-[min(1.5rem,calc(1.1875rem+var(--user-text-boost)))] shrink-0" />
                        <h2 class="text-[calc(0.9375rem+var(--user-text-boost))] font-bold">{{ __('admin.int.hero_title') }}</h2>
                    </div>
                    <p class="max-w-[47.5rem] text-[calc(0.78125rem+var(--user-text-boost))] leading-relaxed text-on-primary/90">
                        {!! __('admin.int.hero_text', ['server' => '<b>'.e(__('admin.int.hero_server')).'</b>']) !!}
                    </p>
                    <div class="mt-3.5 flex flex-wrap items-center gap-2">
                        @foreach (['view' => 'ri-eye', 'event' => 'ri-pulse', 'server' => 'ri-server', 'audience' => 'ri-group', 'ads' => 'ri-advertisement'] as $step => $icon)
                            <span @class(['inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-caption',
                                'bg-surface font-bold text-primary-text' => $step === 'server', 'bg-on-primary/15 font-semibold' => $step !== 'server'])>
                                <x-bs-admin::icon :name="$icon" class="{{ $chipIcon }}" />{{ __('admin.int.flow_'.$step) }}
                            </span>
                            @if ($step !== 'ads')
                                <x-bs-admin::icon name="ri-arrow-right" class="{{ $chipIcon }} opacity-60" />
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- tracked events --}}
                <div class="{{ $card }} px-4.5 py-4" x-data="{ me: 'ev' }">
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2.5">
                        <div class="flex items-center gap-2">
                            <x-bs-admin::icon name="ri-flashlight" class="{{ $glyph }} text-primary-text" />
                            <h2 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.int.events_title') }}</h2>
                            <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()" title="{{ __('admin.int.info_title') }}" aria-label="{{ __('admin.int.events_aria') }}">
                                <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                            </button>
                        </div>
                        <span class="text-caption text-text-muted">{{ __('admin.int.events_note') }}</span>
                    </div>
                    <div x-show="info === me" x-cloak class="{{ $callout }} mb-3">{{ __('admin.int.events_about') }}</div>
                    <ul class="flex flex-wrap gap-2">
                        @foreach ($events as $event => $icon)
                            <li class="inline-flex items-center gap-1.5 rounded-full border border-border bg-surface-muted px-3 py-1.5 text-caption text-text">
                                <x-bs-admin::icon :name="$icon" class="{{ $chipIcon }} text-primary-text" />{{ __('admin.int.ev.'.$event) }}
                            </li>
                        @endforeach
                    </ul>
                </div>

                {{-- tool groups --}}
                @foreach ($groups as $group => $g)
                    @php
                        $keys = $group === 'verify' ? array_keys($providers) : array_keys(array_filter(TrackingProviders::all(), fn (array $t): bool => $t['group'] === $group));
                        $onCount = count(array_filter($keys, fn (string $k): bool => (bool) ($on[$k] ?? false)));
                        $needCount = count(array_filter($keys, fn (string $k): bool => $group === 'verify' ? ($on[$k] ?? false) && trim((string) ($tokens[$k] ?? '')) === '' : $tools[$k]['needsInput']));
                        if ($group === 'advanced' && $serverSide) {
                            $onCount++;
                        }
                        if ($group === 'analytics' && $cloudflareOn) {
                            $onCount++;
                            $needCount += trim($cloudflareToken) === '' ? 1 : 0;
                        }
                        $title = $group === 'verify' ? __('admin.int.group') : __('admin.int.g.'.$group);
                        $desc = $group === 'verify' ? __('admin.int.group_desc') : __('admin.int.g.'.$group.'_desc');
                    @endphp
                    <section class="overflow-hidden {{ $card }}" wire:key="int-group-{{ $group }}" data-jump="{{ $groupJumps[$group] }}"
                             @if ($g['fold']) data-int-fold="{{ $group }}" x-on:bs-jump-open="open = '{{ $group }}'" @endif>
                        @php
                            $head = 'flex w-full flex-wrap items-center gap-2.5 border-b border-border-soft bg-surface-muted px-4 py-3.5 text-left';
                        @endphp
                        @if ($g['fold'])
                            <h2>
                                <button type="button" data-jump-focus class="{{ $head }} cursor-pointer" x-on:click="open = open === '{{ $group }}' ? null : '{{ $group }}'"
                                        x-bind:aria-expanded="(open === '{{ $group }}').toString()" aria-controls="int-body-{{ $group }}">
                                    @include('admin::livewire.integrations.group-head')
                                    <x-bs-admin::icon name="ri-arrow-down-s" class="ml-auto size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))] shrink-0 text-text-muted" x-show="open !== '{{ $group }}'" />
                                    <x-bs-admin::icon name="ri-arrow-up-s" class="ml-auto size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))] shrink-0 text-text-muted" x-show="open === '{{ $group }}'" x-cloak />
                                </button>
                            </h2>
                        @else
                            <div class="{{ $head }}" data-jump-focus tabindex="-1">
                                @include('admin::livewire.integrations.group-head', ['heading' => true])
                            </div>
                        @endif

                        <div id="int-body-{{ $group }}" @if ($g['fold']) x-show="open === '{{ $group }}'" x-cloak @endif>
                            @if ($group === 'support')
                                <div class="{{ $warnBox }} mx-3.5 mt-3">
                                    <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" />
                                    <span>{!! __('admin.int.support_overlap', ['a' => '<b>'.e(__('admin.int.support_overlap_a')).'</b>', 'b' => '<b>'.e(__('admin.int.support_overlap_b')).'</b>']) !!}</span>
                                </div>
                            @elseif ($group === 'intl')
                                <div class="{{ $warnBox }} mx-3.5 mt-3">
                                    <x-bs-admin::icon name="ri-alert" class="{{ $small }} mt-0.5" />
                                    <span>{!! __('admin.int.intl_warn', ['b' => '<b>'.e(__('admin.int.intl_warn_b')).'</b>']) !!}</span>
                                </div>
                            @endif

                            <div class="flex flex-col gap-2.5 p-3.5">
                                @if ($group === 'verify')
                                    @foreach ($providers as $key => $p)
                                        @php
                                            $isOn = (bool) ($on[$key] ?? false);
                                            $code = SiteVerification::extract((string) ($tokens[$key] ?? ''));
                                            $hasError = $errors->has('tokens.'.$key);
                                            $connected = $isOn && $code !== '' && ! $hasError && SiteVerification::valid($key, $code);
                                            $name = __('admin.int.p.'.$key.'.name');
                                            $fieldLabel = __('admin.int.p.'.$key.'.field');
                                            $state = $isOn ? __('admin.int.off') : __('admin.int.on');
                                        @endphp
                                        <div class="rounded-md border border-border bg-surface px-3.5 py-3" x-data="{ me: 'v-{{ $key }}' }" wire:key="int-{{ $key }}" data-jump="{{ $jumps[$key] }}">
                                            <div class="flex items-start gap-3">
                                                <span class="inline-flex size-[2.375rem] shrink-0 items-center justify-center rounded-lg bg-surface-muted" style="color: {{ $p['color'] }}">
                                                    <x-bs-admin::icon :name="$p['icon']" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))]" />
                                                </span>
                                                <div class="min-w-0 flex-1">
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <h3 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $name }}</h3>
                                                        <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()"
                                                                title="{{ __('admin.int.info_btn') }}" aria-label="{{ __('admin.int.info_aria', ['name' => $name]) }}">
                                                            <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                                                        </button>
                                                        @if ($isOn && $code === '')
                                                            <span class="{{ $badge }} bg-danger-soft text-danger-text" title="{{ __('admin.int.need_badge_title') }}"><x-bs-admin::icon name="ri-error-warning" class="{{ $small }}" />{{ __('admin.int.need_badge') }}</span>
                                                        @endif
                                                        <span class="{{ $badge }} bg-surface-muted text-text-muted" title="{{ __('admin.int.meta_title') }}"><x-bs-admin::icon name="ri-code-line" class="{{ $small }}" />{{ __('admin.int.meta_badge') }}</span>
                                                    </div>
                                                    <p class="mt-0.5 text-caption leading-normal break-words text-text-muted">{{ __('admin.int.p.'.$key.'.note') }}</p>
                                                    <div x-show="info === me" x-cloak class="{{ $callout }} mt-2">
                                                        {{ __('admin.int.p.'.$key.'.about') }}
                                                        <a href="{{ $p['learn'] }}" target="_blank" rel="noopener" class="ml-1.5 inline-flex items-center gap-1 font-semibold text-primary-text">{{ __('admin.int.learn') }}<x-bs-admin::icon name="ri-external-link" class="{{ $small }}" /></a>
                                                    </div>
                                                </div>
                                                <x-bs-admin::switch :checked="$isOn" wire:click="toggle('{{ $key }}')" data-jump-on :data-jump-focus="! $isOn"
                                                    aria-label="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" title="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" />
                                            </div>

                                            @if ($isOn)
                                                <div class="mt-3 flex flex-col gap-2.5 border-t border-dashed border-border pt-3">
                                                    <div class="max-w-xl">
                                                        <label for="int-token-{{ $key }}" class="mb-1.5 block text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text">{{ $fieldLabel }}</label>
                                                        <x-bs-admin::input id="int-token-{{ $key }}" data-jump-focus wire:model.live.blur="tokens.{{ $key }}" autocomplete="off" autocapitalize="off" spellcheck="false"
                                                                           placeholder="{{ __('admin.int.p.'.$key.'.ph') }}" aria-label="{{ __('admin.int.field_aria', ['field' => $fieldLabel, 'name' => $name]) }}" />
                                                    </div>
                                                    <div class="flex flex-wrap items-center gap-2.5">
                                                        @if ($connected)
                                                            <span class="{{ $badge }} bg-success-soft text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" class="{{ $small }}" />{{ __('admin.int.valid') }}</span>
                                                        @endif
                                                        <button type="button" class="{{ $guideLink }} no-underline" x-on:click="guide = guide === me ? null : me" x-bind:aria-expanded="(guide === me).toString()">
                                                            <x-bs-admin::icon name="ri-questionnaire-line" class="{{ $small }}" />{{ __('admin.int.how_field', ['field' => mb_strtolower($fieldLabel)]) }}
                                                        </button>
                                                    </div>
                                                    <div x-show="guide === me" x-cloak class="rounded-md border border-border bg-surface-muted px-3 py-2.5">
                                                        <ol class="m-0 flex list-decimal flex-col gap-1.5 pl-5 text-caption leading-relaxed text-text">
                                                            @foreach ([1, 2, 3] as $step)
                                                                <li>{{ __('admin.int.p.'.$key.'.step'.$step) }}</li>
                                                            @endforeach
                                                        </ol>
                                                        <div class="mt-2.5 flex flex-wrap gap-2">
                                                            <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$p['open']" :navigate="false" target="_blank" rel="noopener">
                                                                <x-bs-admin::icon name="ri-external-link" class="{{ $small }}" />{{ __('admin.int.open_page') }}
                                                            </x-bs-admin::button>
                                                            @if ($p['create'] !== '')
                                                                <x-bs-admin::button size="sm" variant="ghost" color="secondary" :href="$p['create']" :navigate="false" target="_blank" rel="noopener">
                                                                    <x-bs-admin::icon name="ri-add" class="{{ $small }}" />{{ __('admin.int.create_new') }}
                                                                </x-bs-admin::button>
                                                            @endif
                                                        </div>
                                                    </div>
                                                    <p class="flex items-center gap-1.5 text-caption {{ $connected ? 'text-success-text' : 'text-text-muted' }}">
                                                        <x-bs-admin::icon :name="$connected ? 'ri-checkbox-circle' : 'ri-time'" class="{{ $glyph }}" />{{ $connected ? __('admin.int.status_added') : __('admin.int.status_wait') }}
                                                    </p>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                @else
                                    {{-- the board's order in «Nâng cao»: tag manager, the server row, then the webhook --}}
                                    @foreach (array_diff($keys, [TrackingProviders::WEBHOOK]) as $key)
                                        @include('admin::livewire.integrations.tool-row', ['key' => $key, 't' => $tools[$key], 'def' => TrackingProviders::get($key)])
                                    @endforeach
                                    @if ($group === 'analytics')
                                        @include('admin::livewire.integrations.cloudflare-row')
                                    @endif
                                    @if ($group === 'advanced')
                                        @include('admin::livewire.integrations.server-row')
                                        @include('admin::livewire.integrations.tool-row', ['key' => TrackingProviders::WEBHOOK, 't' => $tools[TrackingProviders::WEBHOOK], 'def' => TrackingProviders::get(TrackingProviders::WEBHOOK)])
                                    @endif
                                @endif
                            </div>
                        </div>
                    </section>
                @endforeach

                {{-- «Nhờ cài giúp»: the support team sets tracking up (a mail to the platform's support mailbox) --}}
                <div class="flex flex-wrap items-center justify-between gap-3.5 rounded-lg border border-success-base/22 bg-[linear-gradient(120deg,color-mix(in_srgb,var(--color-success-base)_13%,transparent),var(--color-surface-hover))] px-4.5 py-3.75">
                    <div class="flex min-w-0 items-center gap-3">
                        <span class="inline-flex size-9.5 shrink-0 items-center justify-center rounded-[0.5625rem] bg-surface shadow-sm">
                            <x-bs-admin::icon name="ri-customer-service-2" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))] text-success-text" />
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-[calc(0.84375rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.help_title') }}</h2>
                            <p class="mt-0.5 text-caption leading-normal text-text-muted">{{ __('admin.int.help_body', ['platform' => $platform]) }}</p>
                        </div>
                    </div>
                    <x-bs-admin::button color="success" class="shrink-0 gap-1.75 font-semibold" wire:click="requestHelp" wire:loading.attr="disabled" wire:target="requestHelp">
                        <x-bs-admin::icon name="ri-service" class="size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))] shrink-0" />{{ __('admin.int.help_button') }}
                    </x-bs-admin::button>
                </div>

                <p class="px-0.5 text-caption leading-relaxed text-text-muted">
                    <x-bs-admin::icon name="ri-lock" class="inline size-[min(1.5rem,calc(0.875rem+var(--user-text-boost)))] align-[-0.125em] text-success-text" />
                    {{ __('admin.int.lock_note') }}
                </p>
            </div>

            {{-- summary column: under the tools on a narrow frame, beside them (sticky) from 820px --}}
            <aside class="flex min-w-0 flex-col gap-3.5 @min-[51.25rem]/int:sticky @min-[51.25rem]/int:top-[calc(var(--topbar-height)+1rem)] @min-[51.25rem]/int:max-h-[calc(100dvh-var(--topbar-height)-6.5rem)] @min-[51.25rem]/int:w-[19.375rem] @min-[51.25rem]/int:shrink-0 @min-[51.25rem]/int:overflow-y-auto @min-[51.25rem]/int:overscroll-contain @min-[51.25rem]/int:pr-0.5">
                {{-- consent --}}
                <div class="{{ $card }} p-4" x-data="{ me: 'cons' }" data-jump="consent-mode">
                    <div class="mb-3 flex items-center gap-1.5">
                        <x-bs-admin::icon name="ri-shield-check" class="{{ $glyph }} text-primary-text" />
                        <h2 class="text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.consent_title') }}</h2>
                        <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()" title="{{ __('admin.int.info_title') }}" aria-label="{{ __('admin.int.consent_aria') }}">
                            <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                        </button>
                    </div>
                    @if ($policyNote !== null)
                        <x-bs-admin::alert color="warning" role="status" class="mb-2.5 border border-warning-text/25 !px-3 !py-2 !text-caption !leading-normal" data-int-policy-note><div class="flex flex-wrap items-start gap-x-2.5 gap-y-2">
                            <span class="flex min-w-0 flex-[1_1_14rem] items-start gap-2.5">
                                <x-bs-admin::icon name="ri-file-warning" class="mt-px size-[min(1.5rem,calc(0.875rem+var(--user-text-boost)))] shrink-0" />
                                <span class="min-w-0 flex-1 wrap-anywhere">{{ __($policyNote['url'] === null ? 'admin.int.policy_ask' : 'admin.int.policy_fix', [
                                    'page' => $policyNote['title'],
                                    'tools' => \Illuminate\Support\Arr::join(array_map(IntegrationsSettings::toolName(...), $liveTools), __('guide.list.sep'), __('admin.int.list_and')),
                                ]) }}</span>
                            </span>
                            @if ($policyNote['url'] !== null)
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$policyNote['url']">
                                    <x-bs-admin::icon name="ri-edit" class="{{ $chipIcon }}" />{{ __('admin.int.policy_button') }}
                                </x-bs-admin::button>
                            @endif
                        </div></x-bs-admin::alert>
                    @endif
                    <div x-show="info === me" x-cloak class="{{ $callout }} mb-2.5">{{ __('admin.int.consent_about') }}</div>
                    <fieldset class="flex flex-col gap-2">
                        <legend class="sr-only">{{ __('admin.int.consent_group') }}</legend>
                        @foreach (IntegrationsSettings::CONSENT_MODES as $mode)
                            <label class="group flex cursor-pointer items-start gap-2.5 rounded-md border border-border-strong bg-surface px-3 py-2.5 transition-colors hover:border-primary-text has-[:checked]:border-primary-text/40 has-[:checked]:bg-primary-soft has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-primary-text"
                                   wire:key="int-cm-{{ $mode }}">
                                <input type="radio" name="int-consent" value="{{ $mode }}" wire:model.live="consentMode" class="sr-only">
                                <span class="mt-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-full border-2 border-border-input group-has-[:checked]:border-primary">
                                    <span class="hidden size-2 rounded-full bg-primary group-has-[:checked]:block"></span>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('admin.int.cm.'.$mode) }}</span>
                                    <span class="mt-0.5 block text-caption leading-snug text-text-muted">{{ __('admin.int.cm.'.$mode.'_desc') }}</span>
                                </span>
                            </label>
                        @endforeach
                    </fieldset>
                    @php
                        // Google Analytics is the one tool that runs for visitors who were never asked (GoogleTag)
                        $gaUnasked = $consentMode === 'off' && $board['tools']['ga4']['connected'];
                    @endphp
                    @if ($gaUnasked)
                        <div class="{{ $dangerBox }} mt-2.5" data-int-consent-warn>
                            <x-bs-admin::icon name="ri-error-warning" class="{{ $chipIcon }} mt-0.5" />
                            <span>{{ __('admin.int.consent_ga_unasked') }}</span>
                        </div>
                    @endif
                    @if ($board['pixelsOff'] !== [])
                        <div class="mt-2.5 flex items-start gap-1.5 rounded-md bg-info-soft px-2.5 py-2 text-caption leading-normal text-text" data-int-pixels-off>
                            <x-bs-admin::icon name="ri-information" class="{{ $chipIcon }} mt-0.5 text-info-text" />
                            <span class="min-w-0 flex-1">{{ __('admin.int.consent_off_pixels', ['tools' => \Illuminate\Support\Arr::join($board['pixelsOff'], __('guide.list.sep'), __('admin.int.list_and'))]) }}</span>
                        </div>
                    @endif
                    <p class="mt-3 border-t border-border-soft pt-2.5 text-caption text-text-muted">
                        {{ __('admin.int.consent_cats') }}
                        <b class="text-text">{{ $board['cats'] === [] ? '—' : implode(' · ', array_map(fn (string $c): string => __('admin.int.cat.'.$c), $board['cats'])) }}</b>
                    </p>
                </div>

                {{-- speed --}}
                @php
                    $kb = $board['kb'];
                    $barTone = $kb <= 20 ? 'bg-success' : ($kb <= 30 ? 'bg-warning' : 'bg-danger');
                    $kbTone = $kb <= 20 ? 'text-success-text' : ($kb <= 30 ? 'text-warning-text' : 'text-danger-text');
                @endphp
                <div class="{{ $card }} p-4" x-data="{ me: 'cwv' }">
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5">
                            <x-bs-admin::icon name="ri-speed-up" class="{{ $glyph }} text-primary-text" />
                            <h2 class="text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.cwv_title') }}</h2>
                            <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()" title="{{ __('admin.int.info_title') }}" aria-label="{{ __('admin.int.cwv_aria') }}">
                                <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                            </button>
                        </div>
                        <span class="text-caption font-bold {{ $kbTone }}">{{ __('admin.int.cwv_of', ['kb' => $kb]) }}</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-border" aria-hidden="true">
                        <div class="h-full rounded-full transition-[width] {{ $barTone }}" style="width: {{ min(100, (int) round($kb / 30 * 100)) }}%"></div>
                    </div>
                    <div x-show="info === me" x-cloak class="{{ $callout }} mt-2.5">{{ __('admin.int.cwv_about') }}</div>
                    <p class="mt-2 text-caption leading-normal text-text-muted">{{ __('admin.int.'.match (true) {
                        $paused => 'cwv_note_paused',
                        ! $serverSide => 'cwv_note_browser',
                        $board['pixelsSent'] !== [] => 'cwv_note_server_pixel',
                        default => 'cwv_note_server',
                    }, ['tools' => \Illuminate\Support\Arr::join($board['pixelsSent'], __('guide.list.sep'), __('admin.int.list_and'))]) }}</p>
                    @if ($board['hint'] !== null)
                        <div class="{{ $dangerBox }} mt-2">
                            <x-bs-admin::icon name="ri-alert" class="{{ $chipIcon }} mt-0.5" /><span>{{ $board['hint'] }}</span>
                        </div>
                    @endif
                </div>

                {{-- advanced: folded; kept as the member left it when the page redraws --}}
                <details class="group/adv {{ $card }}" wire:ignore.self>
                    <summary class="flex min-h-control cursor-pointer list-none items-center gap-2 px-4 text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong [&::-webkit-details-marker]:hidden">
                        <x-bs-admin::icon name="ri-settings-4" class="{{ $glyph }} text-primary-text" />
                        <span class="min-w-0 flex-auto">{{ __('admin.int.adv_title') }}</span>
                        <span class="text-caption font-normal text-text-muted">{{ __('admin.int.adv_hint') }}</span>
                        <x-bs-admin::icon name="ri-arrow-down-s" class="{{ $glyph }} transition-transform group-open/adv:rotate-180" />
                    </summary>
                    <div class="flex flex-col gap-3.5 px-4 pt-3 pb-4">
                        <div x-data="{ me: 'srv-card' }" data-jump="server-side">
                            <div class="flex items-start justify-between gap-2.5">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5">
                                        <x-bs-admin::icon name="ri-server" class="{{ $glyph }} text-success-text" />
                                        <h3 class="text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.server_title') }}</h3>
                                        <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()" title="{{ __('admin.int.info_title') }}" aria-label="{{ __('admin.int.server_aria') }}">
                                            <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                                        </button>
                                    </div>
                                    <p class="mt-1 text-caption leading-normal text-text-muted">{{ __('admin.int.server_desc') }}</p>
                                </div>
                                <x-bs-admin::switch :checked="$serverSide" wire:click="toggleServerSide" data-jump-focus
                                    :locked="$serverLocked" :aria-describedby="$serverLocked ? 'int-server-lock' : null"
                                    aria-label="{{ __('admin.int.server_title') }}" title="{{ __('admin.int.server_title') }}" />
                            </div>
                            @if ($serverLocked)
                                @include('admin::livewire.integrations.server-lock', ['id' => 'int-server-lock'])
                            @endif
                            <div x-show="info === me" x-cloak class="{{ $callout }} mt-2.5">{{ __('admin.int.server_about') }}</div>
                        </div>

                        @php
                            $secretTools = array_keys(array_filter($tools, fn (array $t): bool => $t['showSecret']));
                        @endphp
                        @if ($secretTools !== [])
                            <div class="flex flex-col gap-2.5">
                                <p class="text-caption leading-normal text-text-muted">{{ __('admin.int.secrets_intro') }}</p>
                                @foreach ($secretTools as $tool)
                                    @php
                                        $saved = (bool) ($secretSaved[$tool] ?? false);
                                        $editing = ! $saved || ($secretReplace[$tool] ?? false);
                                        $secretLabel = __('admin.int.secret_label', ['name' => IntegrationsSettings::TOKEN_NAMES[$tool][0]]);
                                    @endphp
                                    <div class="min-w-0 border-t border-border pt-2.5" wire:key="int-secret-{{ $tool }}">
                                        <div class="mb-1 text-caption font-semibold text-text-strong">{{ TrackingProviders::get($tool)['name'] ?? $tool }}</div>
                                        <label for="int-secret-{{ $tool }}" class="mb-1.5 block text-caption font-semibold text-text">{{ $secretLabel }} <span class="font-normal text-text-muted">{{ __('admin.int.secret_enc') }}</span></label>
                                        @if ($editing)
                                            <x-bs-admin::input id="int-secret-{{ $tool }}" type="password" wire:model.live.blur="secrets.{{ $tool }}" autocomplete="new-password" autocapitalize="off" spellcheck="false"
                                                               placeholder="{{ __('admin.int.secret_ph') }}" />
                                            @if ($saved)
                                                <span class="mt-1 block text-caption text-text-muted">{{ __('admin.int.secret_keep') }}</span>
                                            @endif
                                        @else
                                            <div class="flex min-h-control flex-wrap items-center gap-2">
                                                <span class="{{ $badge }} bg-success-soft font-semibold text-success-text"><x-bs-admin::icon name="ri-lock" class="{{ $small }}" />{{ __('admin.int.secret_saved') }}</span>
                                                <span class="text-caption text-text-muted">{{ __('admin.int.secret_hidden') }}</span>
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="replaceSecret('{{ $tool }}')">{{ __('admin.int.secret_replace') }}</x-bs-admin::button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <div x-data="{ me: 'csp' }">
                            <div class="mb-1 flex items-center gap-1.5">
                                <x-bs-admin::icon name="ri-shield-keyhole" class="{{ $glyph }} text-primary-text" />
                                <h3 class="text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.csp_title') }}</h3>
                                <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()" title="{{ __('admin.int.info_title') }}" aria-label="{{ __('admin.int.csp_aria') }}">
                                    <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                                </button>
                            </div>
                            <div x-show="info === me" x-cloak class="{{ $callout }} mb-2.5">{{ __('admin.int.csp_about') }}</div>
                            <p class="mb-2.5 text-caption leading-normal text-text-muted">{{ __('admin.int.csp_desc') }}</p>
                            <ul class="flex flex-wrap gap-1.5">
                                <li class="inline-flex items-center gap-1 rounded-md border border-success-text/25 bg-success-soft px-2.5 py-1 font-mono text-caption text-success-text"><x-bs-admin::icon name="ri-check" class="{{ $small }}" />'self'</li>
                                @foreach ($board['origins'] as $origin)
                                    <li class="rounded-md border border-border bg-surface-muted px-2.5 py-1 font-mono text-caption text-text">{{ $origin }}</li>
                                @endforeach
                                @if ($board['origins'] === [])
                                    <li class="px-0.5 py-1 text-caption text-success-text">{{ __('admin.int.csp_clean') }}</li>
                                @endif
                            </ul>
                        </div>

                        <p class="text-caption leading-normal text-text-muted"><b class="text-text">{{ __('admin.int.rls_term') }}</b> {{ __('admin.int.rls_desc') }}</p>
                        <p class="text-caption leading-normal text-text-muted"><b class="text-text">{{ __('admin.int.webhook_term') }}</b> {{ __('admin.int.webhook_desc') }}</p>
                    </div>
                </details>

                {{-- security checklist --}}
                @php
                    // with asking off, Google Ads and the pixels run for nobody; tools a plan pauses are not connected
                    $consentCheck = match (true) {
                        $consentMode !== 'off' => ['ri-checkbox-circle-fill', 'text-success-text', __('admin.int.sec_consent_on')],
                        $gaUnasked => ['ri-error-warning-fill', 'text-danger-text', __('admin.int.consent_ga_unasked')],
                        $board['adsSaved'] => ['ri-information-fill', 'text-info-text', __('admin.int.sec_consent_idle')],
                        default => ['ri-checkbox-circle-fill', 'text-success-text', __('admin.int.sec_consent_none')],
                    };
                    $checks = [
                        ['ri-checkbox-circle-fill', 'text-success-text', __('admin.int.sec_signed')],
                        ['ri-checkbox-circle-fill', 'text-success-text', __('admin.int.sec_only_on')],
                        $consentCheck,
                        ['ri-checkbox-circle-fill', 'text-success-text', __('admin.int.sec_keys')],
                    ];
                @endphp
                <div class="{{ $card }} p-4">
                    <div class="mb-2.5 flex items-center gap-2">
                        <x-bs-admin::icon name="ri-shield-star" class="{{ $glyph }} text-success-text" />
                        <h2 class="text-[calc(0.8125rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.sec_title') }}</h2>
                    </div>
                    <ul class="flex flex-col gap-2">
                        @foreach ($checks as [$icon, $tone, $text])
                            <li class="flex items-start gap-2 text-caption leading-snug text-text">
                                <x-bs-admin::icon :name="$icon" class="size-[min(1.5rem,calc(0.875rem+var(--user-text-boost)))] shrink-0 mt-0.5 {{ $tone }}" /><span>{{ $text }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </aside>
        </div>

        {{-- «Thông báo cookie» (board c-dong-y-cookie 5/5b): its own component, published apart from the save bar --}}
        <livewire:admin.consent-notice-settings wire:key="int-consent-notice" />
    </div>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" :undo="$undo !== null ? 'undoRestore' : null" />
</x-bs-admin::settings-shell>
