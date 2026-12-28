@php
    use App\Modules\Admin\Livewire\IntegrationsSettings;
    use App\Modules\Storefront\Tracking\TrackingProviders;

    // One tracking tool's row (board c-integrations-panel, rows of the tool groups): switch, badges and
    // explanation; when on, its id, the load strategy / tag scope / sample share it offers, its guide
    // and whether it is connected. $t is the page's view of the tool, $def the catalog row.
    // The webhook's field takes an address that, once saved, is never shown again: «Đã lưu» with «Thay».
    $isOn = $t['on'];
    $name = IntegrationsSettings::toolName($key);
    $isWebhook = $key === TrackingProviders::WEBHOOK;
    $isPixel = in_array($key, \App\Modules\Storefront\Tracking\AdPixels::TOOLS, true);
    $isChat = in_array($key, \App\Modules\Storefront\Tracking\ChatWidget::TOOLS, true);
    $live = $t['connected'] && $t['waits'] === null;
    $addressSaved = $isWebhook && ($secretSaved[$key] ?? false);
    $addressHidden = $addressSaved && ! ($secretReplace[$key] ?? false);
    $id = trim((string) ($ids[$key] ?? ''));
    $fieldLabel = __('admin.int.t.'.$key.'.label');
    $state = $isOn ? __('admin.int.off') : __('admin.int.on');
    [$example, $learn, $openUrl, $createUrl] = IntegrationsSettings::LINKS[$key];
    [$mark, $markColor] = $marks[$key];
    $strategies = TrackingProviders::strategies($key);
    $recStrategy = TrackingProviders::recommendedStrategy($key);
    $recScope = TrackingProviders::recommendedScope($key);
    $steps = array_values(array_filter([1, 2, 3, 4], fn (int $n): bool => \Illuminate\Support\Facades\Lang::has('admin.int.t.'.$key.'.step'.$n)));
@endphp
<div @class(['rounded-lg border px-3.5 py-3', 'border-primary-text/25 bg-surface-muted' => $isOn, 'border-border bg-surface' => ! $isOn])
     x-data="{ me: 't-{{ $key }}' }" wire:key="int-tool-{{ $key }}" data-int-tool="{{ $key }}" data-jump="{{ str_replace('_', '-', $key) }}" @if ($t['held']) data-held @endif>
    <div class="flex items-start gap-3">
        <span class="inline-flex size-[2.375rem] shrink-0 items-center justify-center rounded-lg" style="color: {{ $markColor }}; background: color-mix(in srgb, {{ $markColor }} 8%, transparent)">
            <x-bs-admin::icon :name="$mark" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))]" />
        </span>
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $name }}</h3>
                <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()"
                        title="{{ __('admin.int.info_btn') }}" aria-label="{{ __('admin.int.info_aria', ['name' => $name]) }}">
                    <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                </button>
                @if ($t['needsInput'])
                    <span class="{{ $badge }} bg-danger-soft text-danger-text" title="{{ __('admin.int.need_badge_title') }}"><x-bs-admin::icon name="ri-error-warning" class="{{ $small }}" />{{ __('admin.int.need_badge') }}</span>
                @endif
                @if ($t['serverRun'] && ! $t['held'])
                    <span class="{{ $badge }} bg-info-soft text-primary-text" title="{{ __('admin.int.server_badge_title') }}"><x-bs-admin::icon name="ri-server" class="{{ $small }}" />{{ __('admin.int.server_badge') }}</span>
                @endif
                @if ($def['consent'] === 'marketing')
                    <span class="{{ $badge }} bg-warning-soft text-warning-text" title="{{ __('admin.int.consent_badge_title') }}"><x-bs-admin::icon name="ri-shield-user" class="{{ $small }}" />{{ __('admin.int.consent_badge') }}</span>
                @endif
                @if ($def['heavy'] && $t['strategy'] === 'now')
                    <span class="{{ $badge }} bg-surface-muted text-text-muted" title="{{ __('admin.int.heavy_title') }}"><x-bs-admin::icon name="ri-scales-3" class="{{ $small }}" />{{ __('admin.int.heavy_badge') }}</span>
                @endif
                @if ($strategies !== [] && $t['strategy'] !== 'now')
                    <span class="{{ $badge }} bg-success-soft text-success-text" title="{{ __('admin.int.opt_title') }}"><x-bs-admin::icon name="ri-rocket-2" class="{{ $small }}" />{{ $t['strategy'] === 'facade' ? __('admin.int.opt_click') : __('admin.int.opt_idle') }}</span>
                @endif
                @if ($key === 'gtm')
                    <span class="{{ $badge }} bg-danger-soft text-danger-text" title="{{ __('admin.int.risky_title') }}"><x-bs-admin::icon name="ri-alert" class="{{ $small }}" />{{ __('admin.int.risky_badge') }}</span>
                @endif
            </div>
            <p class="mt-0.5 text-caption leading-normal break-words text-text-muted">{{ __('admin.int.t.'.$key.'.note') }}</p>
            <div x-show="info === me" x-cloak class="{{ $callout }} mt-2">
                {{ __('admin.int.t.'.$key.'.about') }}
                <a href="{{ $learn }}" target="_blank" rel="noopener" class="ml-1.5 inline-flex items-center gap-1 font-semibold text-primary-text">{{ __('admin.int.learn') }}<x-bs-admin::icon name="ri-external-link" class="{{ $small }}" /></a>
            </div>
            @if ($key === 'gtm' && $board['dupGtm'])
                <div class="{{ $warnBox }} mt-2">
                    <x-bs-admin::icon name="ri-error-warning" class="{{ $small }} mt-0.5" />
                    <span>{!! __('admin.int.double_warn', ['a' => '<b>'.e(__('admin.int.double_warn_a')).'</b>', 'b' => '<b>'.e(__('admin.int.double_warn_b')).'</b>']) !!}</span>
                </div>
            @endif
        </div>
        <x-bs-admin::switch :checked="$isOn" wire:click="toggle('{{ $key }}')" :data-jump-focus="! $isOn"
            aria-label="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" title="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" />
    </div>

    @if ($isOn)
        <div class="mt-3 flex flex-col gap-2.5 border-t border-dashed border-border pt-3">
            <div class="max-w-xl">
                @if ($addressHidden)
                    <span class="mb-1 block text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text">{{ $fieldLabel }}</span>
                    <span class="mb-1.5 block text-caption leading-snug text-text-muted">{{ __('admin.int.t.'.$key.'.hint') }}</span>
                    <div class="flex min-h-control flex-wrap items-center gap-2">
                        <span class="{{ $badge }} bg-success-soft font-semibold text-success-text"><x-bs-admin::icon name="ri-lock" class="{{ $small }}" />{{ __('admin.int.secret_saved') }}</span>
                        <span class="text-caption text-text-muted">{{ __('admin.int.secret_hidden') }}</span>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="replaceSecret('{{ $key }}')">{{ __('admin.int.secret_replace') }}</x-bs-admin::button>
                    </div>
                @else
                    <label for="int-id-{{ $key }}" class="mb-1 block text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text">{{ $fieldLabel }}</label>
                    <span id="int-id-{{ $key }}-hint" class="mb-1.5 block text-caption leading-snug text-text-muted">{{ __('admin.int.t.'.$key.'.hint') }}</span>
                    <x-bs-admin::input id="int-id-{{ $key }}" wire:model.live.blur="ids.{{ $key }}" autocomplete="off" autocapitalize="off" spellcheck="false"
                                       placeholder="{{ $example }}" aria-describedby="int-id-{{ $key }}-hint" aria-label="{{ __('admin.int.field_aria', ['field' => $fieldLabel, 'name' => $name]) }}" />
                    @if ($addressSaved)
                        <span class="mt-1 block text-caption text-text-muted">{{ __('admin.int.wh_keep') }}</span>
                    @endif
                @endif
            </div>
            @if ($isWebhook)
                @include('admin::livewire.integrations.webhook-key')
            @endif

            @if ($isChat)
                <p class="{{ $choiceBox }} flex items-start gap-1.5 text-caption leading-normal text-text">
                    <x-bs-admin::icon :name="$strategyIcons['facade']" class="{{ $small }} mt-px text-primary-text" />
                    <span class="min-w-0">{{ __('admin.int.chat_click') }}</span>
                </p>
            @elseif ($strategies !== [])
                <fieldset class="{{ $choiceBox }}">
                    <legend class="sr-only">{{ __('admin.int.load_title') }}</legend>
                    <div class="{{ $choiceTitle }}" aria-hidden="true"><x-bs-admin::icon name="ri-rocket-2" class="{{ $small }} text-primary-text" />{{ __('admin.int.load_title') }}</div>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($strategies as $s)
                            @php $label = __('admin.int.load_'.$s); @endphp
                            <label class="{{ $choice }}" wire:key="int-{{ $key }}-load-{{ $s }}">
                                <input type="radio" name="int-load-{{ $key }}" value="{{ $s }}" wire:model.live="strategy.{{ $key }}" class="sr-only">
                                <x-bs-admin::icon :name="$strategyIcons[$s]" class="{{ $chipIcon }}" />{{ $s === $recStrategy ? __('admin.int.recommended_opt', ['label' => $label]) : $label }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-caption leading-normal text-text-muted">{{ __('admin.int.load_note.'.match (true) {
                        $def['heavy'] => 'heavy_'.$t['strategy'],
                        $isPixel && $t['strategy'] === 'idle' => 'pixel_idle',
                        default => 'tag_'.$t['strategy'],
                    }) }}</p>
                </fieldset>
            @endif

            @if (TrackingProviders::scopable($key))
                <fieldset class="{{ $choiceBox }}">
                    <legend class="sr-only">{{ __('admin.int.scope_title') }}</legend>
                    <div class="{{ $choiceTitle }}" aria-hidden="true"><x-bs-admin::icon name="ri-filter-3" class="{{ $small }}" />{{ __('admin.int.scope_title') }}</div>
                    <div class="flex flex-wrap gap-2">
                        @foreach (['campaign' => 'ri-crosshair-2', 'all' => 'ri-global'] as $sc => $icon)
                            @php $label = __('admin.int.scope_'.$sc); @endphp
                            <label class="{{ $choice }}" wire:key="int-{{ $key }}-scope-{{ $sc }}">
                                <input type="radio" name="int-scope-{{ $key }}" value="{{ $sc }}" wire:model.live="scope.{{ $key }}" class="sr-only">
                                <x-bs-admin::icon :name="$icon" class="{{ $chipIcon }}" />{{ $sc === $recScope ? __('admin.int.recommended_opt', ['label' => $label]) : $label }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-caption leading-normal text-text-muted">{{ __('admin.int.scope_note.'.$t['scope']) }}</p>
                </fieldset>
            @endif

            @if ($def['replay'])
                <fieldset class="{{ $choiceBox }}">
                    <legend class="sr-only">{{ __('admin.int.sample_title') }}</legend>
                    <div class="{{ $choiceTitle }}" aria-hidden="true"><x-bs-admin::icon name="ri-focus-3" class="{{ $small }}" />{{ __('admin.int.sample_title') }}</div>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($sampleRates as $rate)
                            <label class="{{ $choice }}" wire:key="int-{{ $key }}-sample-{{ $rate }}">
                                <input type="radio" name="int-sample-{{ $key }}" value="{{ $rate }}" wire:model.live="sample.{{ $key }}" class="sr-only">
                                {{ $rate === TrackingProviders::SAMPLE_RATE_RECOMMENDED ? __('admin.int.recommended_opt', ['label' => $rate.'%']) : $rate.'%' }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-caption leading-normal text-text-muted">{{ __('admin.int.sample_note', ['rate' => $t['sample'], 'saved' => 100 - $t['sample']]) }}</p>
                </fieldset>
            @endif

            <div class="flex flex-wrap items-center gap-2.5">
                @if ($t['connected'])
                    <span class="{{ $badge }} bg-success-soft font-semibold text-success-text"><x-bs-admin::icon name="ri-checkbox-circle-fill" class="{{ $small }}" />{{ __('admin.int.valid') }}</span>
                @endif
                @if ($t['held'])
                    @include('admin::livewire.integrations.paused-chip')
                @endif
                <button type="button" class="{{ $guideLink }}" x-on:click="guide = guide === me ? null : me" x-bind:aria-expanded="(guide === me).toString()">
                    <x-bs-admin::icon name="ri-questionnaire-line" class="{{ $small }}" />{{ __('admin.int.how_field', ['field' => mb_strtolower($fieldLabel)]) }}
                </button>
            </div>
            <div x-show="guide === me" x-cloak class="rounded-md border border-border bg-surface-muted px-3 py-2.5">
                <ol class="m-0 flex list-decimal flex-col gap-1.5 pl-5 text-caption leading-relaxed text-text">
                    @foreach ($steps as $step)
                        <li>{{ __('admin.int.t.'.$key.'.step'.$step) }}</li>
                    @endforeach
                </ol>
                <div class="mt-2.5 flex flex-wrap gap-2">
                    @if ($openUrl !== '')
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" :href="$openUrl" :navigate="false" target="_blank" rel="noopener">
                            <x-bs-admin::icon name="ri-external-link" class="{{ $small }}" />{{ __('admin.int.open_page') }}
                        </x-bs-admin::button>
                    @endif
                    @if ($createUrl !== '')
                        <x-bs-admin::button size="sm" variant="ghost" color="secondary" :href="$createUrl" :navigate="false" target="_blank" rel="noopener">
                            <x-bs-admin::icon name="ri-add" class="{{ $small }}" />{{ __('admin.int.create_new') }}
                        </x-bs-admin::button>
                    @endif
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2.5">
                @if ($t['held'])
                    @include('admin::livewire.integrations.paused-status')
                @else
                    <p class="flex items-center gap-1.5 text-caption {{ $live ? 'text-success-text' : 'text-text-muted' }}" data-int-status>
                        <x-bs-admin::icon :name="$live ? 'ri-checkbox-circle-fill' : 'ri-time'" class="{{ $glyph }}" />
                        {{ __('admin.int.'.match (true) {
                            ! $t['connected'] => 'status_wait',
                            $t['waits'] !== null => 'conn_wait_'.$t['waits'],
                            $isPixel && $t['serverRun'] => 'conn_both',
                            $t['serverRun'] || $isWebhook => 'conn_server',
                            default => 'conn_browser',
                        }) }}
                    </p>
                @endif
                @if ($t['canTest'])
                    {{-- «Gửi sự kiện thử»: checks the saved tool on the server (IntegrationsSettings::sendTest) --}}
                    <button type="button" class="{{ $testBtn }}" wire:click="sendTest('{{ $key }}')" wire:loading.attr="disabled" wire:target="sendTest('{{ $key }}')"
                            aria-label="{{ __('admin.int.test_btn_aria', ['name' => $name]) }}">
                        <x-bs-admin::icon name="ri-flask" class="{{ $chipIcon }}" />{{ __('admin.int.test_btn') }}
                    </button>
                @endif
            </div>
            @if (($isPixel || $isChat) && $t['canTest'])
                {{-- what the test found for a pixel with no own domain or for a live chat, and that only one of two chats
                     shows (board c-integrations-panel); the line is always there, out of sight while it has nothing to
                     say, so that the words are announced --}}
                @php
                    $noDomain = $isPixel && $t['waits'] === 'domain' && in_array($key, $needsDomain, true);
                    $chat = $isChat ? $t['chat'] : '';
                    $said = $noDomain || $chat !== '';
                @endphp
                <x-bs-admin::alert color="info" role="status" :data-int-needs-domain="$noDomain" :data-int-chat="$chat === '' ? false : $chat"
                                   :class="$said ? '[overflow-wrap:anywhere]' : 'sr-only'">
                    @if ($said)
                        <span class="flex items-start gap-2 text-caption leading-normal">
                            <x-bs-admin::icon name="ri-information" class="{{ $chipIcon }} mt-px" />
                            <span class="min-w-0 flex-1">{{ $noDomain ? __('admin.int.test_needs_own_domain', ['name' => $name]) : __('admin.int.chat_'.$chat) }}</span>
                        </span>
                    @endif
                </x-bs-admin::alert>
            @endif
        </div>
    @endif
</div>
