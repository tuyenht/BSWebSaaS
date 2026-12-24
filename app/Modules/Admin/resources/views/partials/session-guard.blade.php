{{--
    The admin frame's two connection notices (design board 25: "Phiên sắp hết hạn", "Mất kết nối"),
    driven by Alpine.data('bsSession') in resources/js/admin-session.js:
      - two minutes before the session would end for lack of activity, a dialog counts down with
        "Tiếp tục làm việc" (keeps the session; Esc does the same) and "Đăng xuất"; at 0:00 it says
        the session has ended and "Đăng nhập lại" (Esc too) opens the sign-in again. When this device
        keeps unsaved text (`kept`), the line says so, "Đăng xuất" asks first, and after the end a
        second button «Xoá chữ và thoát» asks, then asks the server whether the session is still
        signed in: it clears the text and opens the sign-in, signing out first when it is (`asking` =
        the step that asks; «Quay lại» or Esc goes back). While it waits the red button is aria-busy;
        when the server cannot say, a red line above the two buttons says nothing was cleared. Tab stays inside, and focus
        goes back where it was when it closes. Activity in any tab of this admin counts. Never shown
        while a support person is signed in as the member (the support bar reminds them).
      - offline: a strip at the top of the content, not over the save bar, with "Kiểm tra lại";
        back online, "Đã kết nối lại." for three seconds.
    A notice the server left for this page (an unknown address sent here) shows once as a toast.
--}}
@php
    $guardUser = auth()->user();
    $warn = $guardUser !== null && (\App\Modules\Admin\Support\AdminPlane::isPlatform()
        || app(\App\Modules\Identity\Support\SupportSession::class)->current() === null);
    $aroundClock = static fn (string $key): array => array_pad(explode('@@', __($key, ['clock' => '@@']), 2), 2, '');
    [$warnBefore, $warnAfter] = $aroundClock('errors.warn.line');
    [$keptBefore, $keptAfter] = $aroundClock('errors.warn.line_kept');
    $notice = session('admin.notice');
@endphp
<div x-data="bsSession(@js([
        'lifetime' => max(3, (int) config('session.lifetime')) * 60,
        'warn' => $warn,
        'ping' => $guardUser !== null ? \App\Modules\Admin\Support\AdminPlane::route('session.ping') : null,
        'expired' => \App\Modules\Admin\Support\AdminPlane::route('session.expired'),
        'state' => \App\Modules\Admin\Support\AdminPlane::route('session.state'),
        'logout' => \App\Modules\Admin\Support\AdminPlane::route('logout'),
        'words' => [
            'extended' => __('errors.warn.extended'),
            'logout' => __('errors.warn.logged_out'),
            'logoutWiped' => __('errors.warn.logged_out_wiped'),
            'ended' => __('errors.expired.title'),
            'endedAsk' => __('errors.warn.wipe_exit_ask'),
            'back' => __('errors.offline.back'),
            'still' => __('errors.offline.still'),
            'notice' => is_string($notice) ? $notice : null,
        ],
    ]))" class="contents">
    {{-- Offline / back online: under the top bar, above the page's own content. --}}
    <template x-if="net === 'off'">
        <div class="te-strip" role="status">
            <x-bs-admin::icon name="ri-wifi-off" class="size-5" />
            <span>{{ __('errors.offline.line') }}</span>
            <x-bs-admin::button size="sm" variant="ghost" x-on:click="recheck()">
                <x-bs-admin::icon name="ri-refresh" class="size-4" /><span>{{ __('errors.offline.recheck') }}</span>
            </x-bs-admin::button>
        </div>
    </template>
    <template x-if="net === 'ok'">
        <div class="te-strip" data-ok="1" role="status">
            <x-bs-admin::icon name="ri-wifi" class="size-5" />
            <span>{{ __('errors.offline.back') }}</span>
        </div>
    </template>

    @if ($warn)
        <template x-if="open">
            <div class="te-ov" x-on:keydown="onKey($event)" x-on:keydown.escape.stop x-on:mousedown.self.prevent>
                <div class="te-dlg" tabindex="-1" role="alertdialog" aria-modal="true" aria-labelledby="te-w-t" aria-describedby="te-w-d" x-ref="dlg" x-trap.noreturn.noautofocus="true">
                    <h2 class="te-dlg-t" id="te-w-t" x-text="ended ? @js(__('errors.expired.title')) : @js(__('errors.warn.title'))"></h2>
                    <template x-if="! asking">
                        <p class="te-l" id="te-w-d">
                            <span x-show="! ended && ! kept">{{ $warnBefore }}<span class="te-clock" x-text="clock"></span>{{ $warnAfter }}</span>
                            <span x-show="! ended && kept">{{ $keptBefore }}<span class="te-clock" x-text="clock"></span>{{ $keptAfter }}</span>
                            <span x-show="ended && ! kept">{{ __('errors.warn.ended_line') }}</span>
                            <span x-show="ended && kept">{{ __('errors.warn.ended_line_kept') }}</span>
                        </p>
                    </template>
                    <template x-if="! asking">
                        <div class="te-dlg-a">
                            <template x-if="! ended || kept">
                                <x-bs-admin::button variant="outline" color="secondary" x-on:click="secondary()">
                                    <span x-show="! ended" class="inline-flex items-center gap-1.5"><x-bs-admin::icon name="ri-logout-box-r" class="size-4" /><span>{{ __('errors.warn.logout') }}</span></span>
                                    <span x-show="ended" class="inline-flex items-center gap-1.5"><x-bs-admin::icon name="ri-delete-bin" class="size-4" /><span>{{ __('errors.warn.wipe_exit') }}</span></span>
                                </x-bs-admin::button>
                            </template>
                            <x-bs-admin::button data-te-first x-on:click="extend()">
                                <span x-show="! ended" class="inline-flex items-center gap-2"><x-bs-admin::icon name="ri-play-circle" class="size-4" /><span>{{ __('errors.warn.continue') }}</span></span>
                                <span x-show="ended" class="inline-flex items-center gap-2"><x-bs-admin::icon name="ri-login-box" class="size-4" /><span>{{ __('errors.expired.login') }}</span></span>
                            </x-bs-admin::button>
                        </div>
                    </template>
                    {{-- The step that asks before kept text is cleared: «Quay lại» takes the focus and is
                         described by the question, so a screen reader says it as the step appears
                         (the dialog's own aria-describedby is read only when it opens). --}}
                    <template x-if="asking">
                        <p class="te-l" id="te-w-d">
                            <span x-show="! ended"><b>{{ __('errors.warn.wipe_ask') }}</b> {{ __('errors.warn.wipe_ask_note') }}</span>
                            <span x-show="ended"><b>{{ __('errors.warn.wipe_exit_ask') }}</b> {{ __('errors.warn.wipe_exit_note') }}</span>
                        </p>
                    </template>
                    {{-- «Xoá và thoát» could not get the server's word: nothing was cleared (gone while it tries again). --}}
                    <template x-if="asking && exitFailed">
                        <p class="te-werr" role="alert">
                            <x-bs-admin::icon name="ri-wifi-off" class="size-5 shrink-0" /><span>{{ __('errors.warn.wipe_exit_failed') }}</span>
                        </p>
                    </template>
                    <template x-if="asking">
                        <div class="te-dlg-a">
                            <x-bs-admin::button variant="outline" color="secondary" data-te-first aria-describedby="te-w-d" x-on:click="back()">
                                <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" /><span>{{ __('admin.back') }}</span>
                            </x-bs-admin::button>
                            <x-bs-admin::button color="danger" x-on:click="wipe()" x-bind:aria-busy="exiting ? 'true' : null">
                                <x-bs-admin::icon name="ri-delete-bin" class="size-4" />
                                <span x-show="! ended">{{ __('errors.warn.wipe_ask_go') }}</span>
                                <span x-show="ended">{{ __('errors.warn.wipe_exit_go') }}</span>
                            </x-bs-admin::button>
                        </div>
                    </template>
                </div>
            </div>
        </template>
        <form method="POST" action="{{ \App\Modules\Admin\Support\AdminPlane::route('logout') }}" x-ref="logoutForm" data-bs-signout hidden>@csrf</form>
    @endif
    <div class="sr-only" aria-live="polite" x-text="live"></div>
</div>
{{--
    An update refused because the website stopped being open while this tab was (design board 25, «Tab đang
    mở khi website vừa tạm ngưng»): a box, and once it is closed a strip at the top of the page. `kind` is who
    reads it, as the server says (ResumePausedSite::openTabReader): `owner`, `hold` (an owner or admin whom the
    trial does not let open it right away), `member` or `closed`.
    Both dialogs here can hold the focus themselves (tabindex): a click on their words keeps it inside, so the
    next Escape is theirs and not the form's behind.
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
