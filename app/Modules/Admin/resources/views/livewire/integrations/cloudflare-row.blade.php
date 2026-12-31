@php
    // Cloudflare Web Analytics (board c-integrations-panel, last row of the measuring group): the switch
    // and the token. It sets no cookie, so there is no consent badge and no load, scope or sample choice.
    // Cloudflare takes no test event: the test button says where the numbers appear instead.
    $name = 'Cloudflare Web Analytics';
    $fieldLabel = __('admin.int.cfwa.label');
    $state = $cloudflareOn ? __('admin.int.off') : __('admin.int.on');
    $empty = trim($cloudflareToken) === '';
    $connected = $cloudflareOn && \App\Modules\Theme\Chrome\WebAnalytics::valid(trim($cloudflareToken));
    // switched on, but the plan has no tracking tools: the website does not print it (PageChrome)
    $held = $paused && $cloudflareOn;
    $live = $connected && ! $held;
@endphp
<div @class(['rounded-lg border px-3.5 py-3', 'border-primary-text/25 bg-surface-muted' => $cloudflareOn, 'border-border bg-surface' => ! $cloudflareOn])
     x-data="{ me: 't-cloudflare', tested: false }" wire:key="int-cloudflare" data-int-cloudflare>
    <div class="flex items-start gap-3">
        <span class="inline-flex size-[2.375rem] shrink-0 items-center justify-center rounded-lg" style="color: #b45309; background: color-mix(in srgb, #b45309 8%, transparent)">
            <x-bs-admin::icon name="ri-cloud" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))]" />
        </span>
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $name }}</h3>
                <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()"
                        title="{{ __('admin.int.info_btn') }}" aria-label="{{ __('admin.int.info_aria', ['name' => $name]) }}">
                    <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                </button>
                @if ($cloudflareOn && $empty)
                    <span class="{{ $badge }} bg-danger-soft text-danger-text" title="{{ __('admin.int.need_badge_title') }}"><x-bs-admin::icon name="ri-error-warning" class="{{ $small }}" />{{ __('admin.int.need_badge') }}</span>
                @endif
            </div>
            <p class="mt-0.5 text-caption leading-normal break-words text-text-muted">{{ __('admin.int.cfwa.note') }}</p>
            <div x-show="info === me" x-cloak class="{{ $callout }} mt-2">
                {{ __('admin.int.cfwa.about') }}
                <a href="https://developers.cloudflare.com/web-analytics/" target="_blank" rel="noopener" class="ml-1.5 inline-flex items-center gap-1 font-semibold text-primary-text">{{ __('admin.int.learn') }}<x-bs-admin::icon name="ri-external-link" class="{{ $small }}" /></a>
            </div>
        </div>
        <x-bs-admin::switch :checked="$cloudflareOn" wire:click="toggleCloudflare"
            aria-label="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" title="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" />
    </div>

    @if ($cloudflareOn)
        <div class="mt-3 flex flex-col gap-2.5 border-t border-dashed border-border pt-3">
            <div class="max-w-xl">
                <label for="int-cloudflare-token" class="mb-1 block text-[calc(0.78125rem+var(--user-text-boost))] font-semibold text-text">{{ $fieldLabel }}</label>
                <span id="int-cloudflare-hint" class="mb-1.5 block text-caption leading-snug text-text-muted">{{ __('admin.int.cfwa.hint') }}</span>
                <x-bs-admin::input id="int-cloudflare-token" wire:model.live.blur="cloudflareToken" autocomplete="off" autocapitalize="off" spellcheck="false"
                                   placeholder="0123456789abcdef0123456789abcdef" aria-describedby="int-cloudflare-hint" aria-label="{{ __('admin.int.field_aria', ['field' => $fieldLabel, 'name' => $name]) }}" />
            </div>
            <div class="flex flex-wrap items-center gap-2.5">
                @if ($held)
                    @include('admin::livewire.integrations.paused-chip')
                @endif
                @if ($connected)
                    <span class="{{ $badge }} bg-success-soft font-semibold text-success-text"><x-bs-admin::icon name="ri-checkbox-circle-fill" class="{{ $small }}" />{{ __('admin.int.valid') }}</span>
                @endif
                <button type="button" class="{{ $guideLink }}" x-on:click="guide = guide === me ? null : me" x-bind:aria-expanded="(guide === me).toString()">
                    <x-bs-admin::icon name="ri-questionnaire-line" class="{{ $small }}" />{{ __('admin.int.how_field', ['field' => mb_strtolower($fieldLabel)]) }}
                </button>
            </div>
            <div x-show="guide === me" x-cloak class="rounded-md border border-border bg-surface-muted px-3 py-2.5">
                <ol class="m-0 flex list-decimal flex-col gap-1.5 pl-5 text-caption leading-relaxed text-text">
                    @foreach ([1, 2, 3] as $step)
                        <li>{{ __('admin.int.cfwa.step'.$step) }}</li>
                    @endforeach
                </ol>
                <div class="mt-2.5 flex flex-wrap gap-2">
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" href="https://dash.cloudflare.com/" :navigate="false" target="_blank" rel="noopener">
                        <x-bs-admin::icon name="ri-external-link" class="{{ $small }}" />{{ __('admin.int.open_page') }}
                    </x-bs-admin::button>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2.5">
                @if ($held)
                    @include('admin::livewire.integrations.paused-status')
                @else
                    <p class="flex items-center gap-1.5 text-caption {{ $live ? 'text-success-text' : 'text-text-muted' }}">
                        <x-bs-admin::icon :name="$live ? 'ri-checkbox-circle-fill' : 'ri-time'" class="{{ $glyph }}" />{{ $live ? __('admin.int.conn_browser') : __('admin.int.status_wait') }}
                    </p>
                @endif
                @if ($live)
                    <button type="button" class="{{ $testBtn }}" x-on:click="tested = true" aria-label="{{ __('admin.int.test_btn_aria', ['name' => $name]) }}">
                        <x-bs-admin::icon name="ri-flask" class="{{ $chipIcon }}" />{{ __('admin.int.test_btn') }}
                    </button>
                @endif
            </div>
            @if ($live)
                {{-- always there, so that the words are announced when they appear --}}
                <x-bs-admin::alert color="info" role="status" class="sr-only" x-bind:class="{ 'sr-only': ! tested }">
                    <template x-if="tested">
                        <span class="flex items-start gap-2 text-caption leading-normal">
                            <x-bs-admin::icon name="ri-information" class="{{ $chipIcon }} mt-px" /><span class="min-w-0 flex-1">{{ __('admin.int.cfwa.test') }}</span>
                        </span>
                    </template>
                </x-bs-admin::alert>
            @endif
        </div>
    @endif
</div>
