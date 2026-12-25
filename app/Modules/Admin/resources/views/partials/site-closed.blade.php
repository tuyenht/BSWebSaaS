{{--
    An update refused because the website stopped being open while this tab was (design board 25, «Tab đang
    mở khi website vừa tạm ngưng»): a box, and once it is closed a strip at the top of the page. `kind` is who
    reads it, as the server says (ResumePausedSite::openTabReader): `owner`, `hold` (an owner or admin whom the
    trial does not let open it right away), `member` or `closed`. Driven by Alpine.data('bsSiteClosed') in
    resources/js/admin-session.js. Only on the pages of a website: the platform's own pages have none that
    could close.
    This dialog, like those of partials/session-guard, can hold the focus itself (tabindex): a click on its
    words keeps it inside, so the next Escape is its own and not the form's behind.
--}}
@php($supportChannel = \App\Modules\Admin\Errors\SupportChannels::links()[0] ?? null)
<div x-data="bsSiteClosed" class="contents">
    <template x-if="kind !== null && shut">
        <div class="te-strip" data-stale-ui x-init="measureStrip($el)">
            <x-bs-admin::icon name="ri-pause-circle" class="size-5" />
            <span>
                <span x-show="kind === 'owner'">{{ __('errors.stale.strip_owner') }}</span>
                <span x-show="kind === 'hold'">{{ __('errors.stale.strip_hold') }}</span>
                <span x-show="kind === 'member'">{{ __('errors.stale.strip_member') }}</span>
                <span x-show="kind === 'closed'">{{ __('errors.stale.strip_closed') }}</span>
            </span>
            <x-bs-admin::button size="sm" variant="ghost" x-on:click="reload()">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('errors.reload') }}</span>
            </x-bs-admin::button>
        </div>
    </template>
    {{-- Always in the page, so the strip's words are announced when they appear; emptied after, so reading
         through the page meets them once. --}}
    <div class="sr-only" aria-live="polite" data-stale-live x-text="speaking && kind !== null && shut ? { owner: @js(__('errors.stale.strip_owner')), hold: @js(__('errors.stale.strip_hold')), member: @js(__('errors.stale.strip_member')), closed: @js(__('errors.stale.strip_closed')) }[kind] : ''"></div>
    <template x-if="kind !== null && ! shut">
        <div class="te-ov" data-stale-ui x-on:keydown="onKey($event)" x-on:mousedown.self.prevent>
            <div class="te-dlg" tabindex="-1" role="alertdialog" aria-modal="true" aria-labelledby="te-s-t" aria-describedby="te-s-d te-s-k" x-ref="dlg" x-trap.noreturn.noautofocus="true">
                <h2 class="te-dlg-t" id="te-s-t">{{ __('errors.suspended.title') }}</h2>
                <p class="te-l" id="te-s-d">
                    <span x-show="kind === 'owner'">{{ __('errors.stale.line_owner') }}</span>
                    <span x-show="kind === 'hold'">{{ __('errors.stale.line_hold') }}</span>
                    <span x-show="kind === 'member'">{{ __('errors.stale.line_member') }}</span>
                    <span x-show="kind === 'closed'">{{ __('errors.suspended.line') }}</span>
                </p>
                <p class="te-l te-st-keep" id="te-s-k">
                    <x-bs-admin::icon name="ri-file-copy" class="size-4" />
                    <span x-show="kind === 'owner'">{{ __('errors.stale.keep_owner') }}</span>
                    <span x-show="kind === 'hold'">{{ __('errors.stale.keep_hold') }}</span>
                    <span x-show="kind === 'member' || kind === 'closed'">{{ __('errors.stale.keep_other') }}</span>
                </p>
                <div class="te-dlg-a">
                    <template x-if="kind === 'owner' || kind === 'hold'">
                        <x-bs-admin::button variant="outline" color="secondary" x-on:click="close()">
                            <x-bs-admin::icon name="ri-close" class="size-4" /><span>{{ __('admin.close') }}</span>
                        </x-bs-admin::button>
                    </template>
                    <template x-if="kind === 'owner' || kind === 'hold'">
                        <x-bs-admin::button data-te-first x-on:click="reload()">
                            <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('errors.reload') }}</span>
                        </x-bs-admin::button>
                    </template>
                    <template x-if="kind === 'member'">
                        <x-bs-admin::button variant="outline" color="secondary" x-on:click="reload()">
                            <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('errors.reload') }}</span>
                        </x-bs-admin::button>
                    </template>
                    @if ($supportChannel !== null)
                        <template x-if="kind === 'closed'">
                            <x-bs-admin::button variant="outline" color="secondary" :href="$supportChannel['href']" :navigate="false" :target="str_starts_with($supportChannel['href'], 'https:') ? '_blank' : null" rel="noopener">
                                <x-bs-admin::icon name="ri-customer-service-2" class="size-4" /><span>{{ __('errors.support') }}</span>
                            </x-bs-admin::button>
                        </template>
                    @endif
                    <template x-if="kind === 'member' || kind === 'closed'">
                        <x-bs-admin::button data-te-first x-on:click="close()">
                            <x-bs-admin::icon name="ri-check" class="size-4" /><span>{{ __('errors.stale.ok') }}</span>
                        </x-bs-admin::button>
                    </template>
                </div>
            </div>
        </div>
    </template>
</div>
