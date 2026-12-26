@php
    // The board's «Đo lường nâng cao (máy chủ)» row: here it is the website's server-side switch (the
    // same one as in «Nâng cao»), run on the platform's own measurement servers. The board's custom
    // tracking domain is not offered.
    $name = __('admin.int.t.sgtm.name');
    $state = $serverSide ? __('admin.int.off') : __('admin.int.on');
@endphp
<div @class(['rounded-lg border px-3.5 py-3', 'border-primary-text/25 bg-surface-muted' => $serverSide, 'border-border bg-surface' => ! $serverSide])
     x-data="{ me: 't-server' }" wire:key="int-tool-server" data-int-tool="server" @if ($paused && $serverSide) data-held @endif>
    <div class="flex items-start gap-3">
        <span class="inline-flex size-[2.375rem] shrink-0 items-center justify-center rounded-lg bg-success-soft text-success-text">
            <x-bs-admin::icon name="ri-server" class="size-[min(1.5rem,calc(1.25rem+var(--user-text-boost)))]" />
        </span>
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-[calc(0.84375rem+var(--user-text-boost))] font-semibold text-text-strong">{{ $name }}</h3>
                <button type="button" class="{{ $infoBtn }}" x-on:click="info = info === me ? null : me" x-bind:aria-expanded="(info === me).toString()"
                        title="{{ __('admin.int.info_btn') }}" aria-label="{{ __('admin.int.info_aria', ['name' => $name]) }}">
                    <x-bs-admin::icon name="ri-information" class="{{ $glyph }}" />
                </button>
                <span class="{{ $badge }} bg-success-soft text-success-text" title="{{ __('admin.int.rec_title') }}"><x-bs-admin::icon name="ri-star-fill" class="{{ $small }}" />{{ __('admin.int.rec_badge') }}</span>
                @if ($serverSide && ! $paused)
                    <span class="{{ $badge }} bg-info-soft text-primary-text" title="{{ __('admin.int.server_badge_title') }}"><x-bs-admin::icon name="ri-server" class="{{ $small }}" />{{ __('admin.int.server_badge') }}</span>
                @endif
                <span class="{{ $badge }} bg-warning-soft text-warning-text" title="{{ __('admin.int.consent_badge_title') }}"><x-bs-admin::icon name="ri-shield-user" class="{{ $small }}" />{{ __('admin.int.consent_badge') }}</span>
            </div>
            <p class="mt-0.5 text-caption leading-normal break-words text-text-muted">{{ __('admin.int.t.sgtm.note') }}</p>
            <div x-show="info === me" x-cloak class="{{ $callout }} mt-2">
                {{ __('admin.int.t.sgtm.about') }}
                <a href="https://developers.google.com/tag-platform/tag-manager/server-side" target="_blank" rel="noopener" class="ml-1.5 inline-flex items-center gap-1 font-semibold text-primary-text">{{ __('admin.int.learn') }}<x-bs-admin::icon name="ri-external-link" class="{{ $small }}" /></a>
            </div>
        </div>
        <x-bs-admin::switch :checked="$serverSide" :wire:click="$serverLocked ? null : 'toggleServerSide'"
            class="aria-disabled:cursor-not-allowed aria-disabled:opacity-60" :aria-disabled="$serverLocked ? 'true' : null" :aria-describedby="$serverLocked ? 'int-server-row-lock' : null"
            aria-label="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" title="{{ __('admin.int.switch_aria', ['state' => $state, 'name' => $name]) }}" />
    </div>
    @if ($serverLocked)
        @include('admin::livewire.integrations.server-lock', ['id' => 'int-server-row-lock'])
    @elseif ($serverSide && $paused)
        <div class="mt-3 flex flex-col items-start gap-2.5 border-t border-dashed border-border pt-3">
            @include('admin::livewire.integrations.paused-chip')
            @include('admin::livewire.integrations.paused-status')
        </div>
    @elseif ($serverSide)
        <div class="mt-3 border-t border-dashed border-border pt-3">
            <div class="flex items-start gap-2 rounded-lg border border-success-text/20 bg-success-soft px-3 py-2.5 text-caption leading-normal text-success-text">
                <x-bs-admin::icon name="ri-checkbox-circle-fill" class="size-[min(1.5rem,calc(0.9375rem+var(--user-text-boost)))] shrink-0 mt-0.5" />
                <span>{!! __('admin.int.managed_note', ['b' => '<b>'.e(__('admin.int.managed_note_b', ['platform' => $platform])).'</b>']) !!}</span>
            </div>
        </div>
    @endif
</div>
