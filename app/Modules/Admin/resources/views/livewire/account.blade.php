{{--
    My account (Tài khoản của tôi) — ported 1:1 from design board 23 and its linked-accounts child.
    Sections: profile, security (password + two-factor), signed-in devices, linked sign-in accounts, preferences
    (language, light/dark, text size, motion, high contrast, notifications). Layout and type: resources/css/admin-account.css,
    its own Vite entry linked below (@assets puts it in the head once, on a full load and after wire:navigate).
    During a support session every control is disabled and the server refuses each change.
    «Liên kết» asks for the password in the shared modal below ($dialog 'link') before going to the provider.
    On the platform console ($platform) the header names the console instead of a website, «Liên kết» goes on to the
    console's own link flow (platform.oauth.start), and the notification choices give way to the board's note
    (the console's notices offer no choice per kind yet).
    Platform staff sign in with no linked account: on «Tài khoản liên kết» ($linkedStaff) nothing promises it.
    Platform staff, and a member with the app on a website that asks for it ($keepsAuthenticator), see the «required»
    chip and the rule line in place of «Tắt xác thực 2 lớp»; every other member keeps the off button.
    «Chuyển sang điện thoại mới» ($mvStep 1–4) moves the authenticator app while two-step sign-in stays on; its
    steps replace the «Đang bật» block. The server moves focus between its steps (account-focus, board 23's order).
    «Đổi email» (beside the sign-in email) opens the «Đổi email đăng nhập» dialog in the shared modal below
    ($dialog 'email', its step in $emailStep 1–3); closing it any way drops the pending change.
    «Khóa truy cập (passkey)» lists this host's passkeys; its add / rename / remove dialogs share the modal below.
    The server cannot tell whether the browser makes passkeys: admin-passkey.js (lazy part bsPasskey) sets
    $pkUnsupported, runs the browser's prompt when the server asks (account-passkey-create) and hands the
    answer back; it never opens a prompt by itself.
    The signed-in devices list leaves a support session out: its "Nhân viên hỗ trợ" row and end
    button wait for their design (the server already ends it with "Đăng xuất mọi thiết bị khác").
    A new password and a new sign-in email give this browser a new session while the page stays: data-csrf
    carries its form token, which admin-session.js puts where this frame's scripts and Livewire read it.
--}}
@php
    $t = fn (string $key, array $replace = []): string => __('admin.account.'.$key, $replace);
    $tabs = [
        'profile' => ['ri-user-3', $t('tab_profile')],
        'security' => ['ri-shield-keyhole', $t('tab_security')],
        'sessions' => ['ri-computer', $t('tab_sessions')],
        'linked' => ['ri-links', $t('tab_linked')],
        'prefs' => ['ri-settings-3', $t('tab_prefs')],
    ];
    $lockId = $readOnly ? 'ac-lockwhy' : null;
    // a new password and every two-step sign-in change ask for the password again: without one their buttons are off and point at the reason
    $tfaDis = $noPassword ? 'true' : null;
    $tfaWhy = $lockId ?? ($noPassword ? 'ac-tfa-nopw' : null);
    $tfaDialog = fn (string $kind) => $noPassword ? null : new \Illuminate\Support\HtmlString("openDialog('{$kind}')");
    $profileDirty = '$wire.profileName.trim() !== $wire.savedName || $wire.profileTitle.trim() !== $wire.savedTitle || $wire.profilePhone.trim() !== $wire.savedPhone';
    $glyph = 'size-[calc(1.0625rem+var(--user-text-boost))] shrink-0';
    $small = 'size-[1.15em] shrink-0';
    $providerIcons = ['google' => 'ri-google', 'microsoft' => 'ri-microsoft', 'facebook' => 'ri-facebook-circle', 'yahoo' => 'mail'];
    $groupIcons = ['workflow' => 'ri-git-pull-request', 'lead' => 'ri-mail', 'security' => 'ri-shield-keyhole', 'system' => 'ri-settings-3'];
@endphp
<div class="ac-c" data-screen="account" data-csrf="{{ csrf_token() }}" x-data
     x-on:account-focus.window="$nextTick(() => requestAnimationFrame(() => document.getElementById($event.detail.id)?.focus()))">
    @assets
        @vite('resources/css/admin-account.css')
    @endassets
    <div class="mx-auto flex max-w-[1120px] flex-col gap-4">
        <header>
            <h1 class="ac-h1">{{ $t('title') }}</h1>
            <p class="ac-desc">{{ $t('desc') }}</p>
        </header>

        <div class="ac-card ac-id">
            <span class="ac-av" aria-hidden="true">{{ $initials }}</span>
            <div class="flex min-w-0 flex-[1_1_220px] flex-col gap-0.5">
                <span class="ac-nm">{{ $user->name }}</span>
                <span class="text-text-muted [overflow-wrap:anywhere]">{{ $user->email }}</span>
            </div>
            <div class="flex max-w-full flex-none flex-wrap gap-1.5">
                @if ($roleLabel)
                    <span class="ac-chip" data-t="brand"><x-bs-admin::icon name="ri-shield-user" class="{{ $small }}" />{{ $roleLabel }}</span>
                @endif
                @if ($platform)
                    <span class="ac-chip"><x-bs-admin::icon name="ri-server" class="{{ $small }}" />{{ $t('plane_platform', ['name' => $platformName]) }}</span>
                @elseif ($siteName !== '')
                    <span class="ac-chip"><x-bs-admin::icon name="ri-store-2" class="{{ $small }}" />{{ $t('plane_site', ['site' => $siteName]) }}</span>
                @endif
            </div>
        </div>

        @if ($readOnly)
            <div class="ac-al" data-k="warning" role="note" id="ac-lockwhy">
                <x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $glyph }}" />
                <span><strong>{{ $t('ro_title') }}</strong> {{ $t('ro_body') }}</span>
            </div>
        @endif
        @if ($needTwoFactor)
            <div class="ac-al" data-k="warning" role="note">
                <x-bs-admin::icon name="ri-shield-keyhole" class="mt-0.5 {{ $glyph }}" />
                <span><strong>{{ $t($platform ? 'tfa_plat_need_title' : 'tfa_site_need_title') }}</strong> {{ $t(($platform ? 'tfa_plat_need_body' : 'tfa_site_need_body').($noPassword ? '_no_password' : '')) }}</span>
            </div>
        @endif

        <div class="ac-body">
            <nav class="ac-card ac-nav" role="tablist" aria-orientation="vertical" aria-label="{{ $t('tabs_label') }}"
                 x-data
                 @keydown.arrow-down.prevent="$focus.wrap().next()" @keydown.arrow-up.prevent="$focus.wrap().previous()">
                @foreach ($tabs as $key => [$icon, $label])
                    <button type="button" role="tab" id="ac-tab-{{ $key }}" aria-controls="ac-panel"
                            aria-selected="{{ $tab === $key ? 'true' : 'false' }}" tabindex="{{ $tab === $key ? '0' : '-1' }}"
                            wire:click="$set('tab', '{{ $key }}')">
                        <x-bs-admin::icon :name="$icon" class="{{ $glyph }}" />
                        <span>{{ $label }}</span>
                        @if ($key === 'profile')
                            <span class="ac-udot" x-cloak x-show="{{ $profileDirty }}">{{ $t('unsaved') }}</span>
                        @endif
                    </button>
                @endforeach
            </nav>

            <div class="flex min-w-0 flex-col gap-4">
                <label class="ac-sel">
                    <span class="ac-lab">{{ $t('tabs_select') }}</span>
                    <select class="field ac-select" wire:model.live="tab" aria-label="{{ $t('tabs_label') }}">
                        @foreach ($tabs as $key => [$icon, $label])
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <div id="ac-panel" role="tabpanel" aria-labelledby="ac-tab-{{ $tab }}" class="flex min-w-0 flex-col gap-4">
                    {{-- ─────────────── profile ─────────────── --}}
                    @if ($tab === 'profile')
                        <section class="ac-card" aria-labelledby="ac-h-prof">
                            <div class="ac-ch"><h2 class="ac-h3" id="ac-h-prof">{{ $t('tab_profile') }}</h2></div>
                            <div class="ac-cb">
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
                                    <span class="ac-av lg" aria-hidden="true">{{ $initials }}</span>
                                    <div class="min-w-0 flex-[1_1_220px]">
                                        <div class="ac-sub flex flex-wrap items-center gap-1.5">{{ $t('avatar') }} <span class="ac-chip"><x-bs-admin::icon name="ri-time" class="{{ $small }}" />{{ $t('later') }}</span></div>
                                        <p class="ac-rule">{{ $t('avatar_hint') }}</p>
                                    </div>
                                </div>

                                <div class="ac-f2">
                                    <div class="ac-span" x-data="{ max: {{ \App\Modules\Admin\Livewire\Account::NAME_MAX }} }">
                                        <label class="ac-lab" for="ac-name">{{ $t('name') }} <span class="font-bold text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ $t('required') }}</span></label>
                                        <input id="ac-name" class="field ac-in" autocomplete="name" maxlength="140" placeholder="Nguyễn Ngọc Anh"
                                               wire:model.blur.live.blur="profileName" @disabled($readOnly)
                                               @error('profileName') aria-invalid="true" @enderror aria-describedby="ac-name-h">
                                        @error('profileName')
                                            <p class="ac-err" id="ac-name-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                        @else
                                            <p class="ac-hint" id="ac-name-h">{{ $t('name_hint') }} <span x-text="@js($t('name_count', ['count' => '__N__'])).replace('__N__', $wire.profileName.length)"></span></p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="ac-lab" for="ac-title">{{ $t('job_title') }}</label>
                                        <input id="ac-title" class="field ac-in" autocomplete="organization-title" placeholder="{{ $t('job_title_placeholder') }}"
                                               wire:model.blur.live.blur="profileTitle" @disabled($readOnly)
                                               @error('profileTitle') aria-invalid="true" @enderror aria-describedby="ac-title-h">
                                        @error('profileTitle')
                                            <p class="ac-err" id="ac-title-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                        @else
                                            <p class="ac-hint" id="ac-title-h">{{ $t('job_title_hint') }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="ac-lab" for="ac-phone">{{ $t('phone') }}</label>
                                        <input id="ac-phone" class="field ac-in" type="tel" inputmode="tel" autocomplete="tel" placeholder="{{ $t('phone_placeholder') }}"
                                               wire:model.blur.live.blur="profilePhone" @disabled($readOnly)
                                               @error('profilePhone') aria-invalid="true" @enderror aria-describedby="ac-phone-h">
                                        @error('profilePhone')
                                            <p class="ac-err" id="ac-phone-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                        @else
                                            <p class="ac-hint" id="ac-phone-h">{{ $t('phone_hint') }}</p>
                                        @enderror
                                    </div>
                                </div>

                                <div class="m-0 h-px bg-border"></div>
                                <div>
                                    <div class="ac-lab" id="ac-email-l">{{ $t('email') }}</div>
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                        <span class="ac-mono min-w-0 flex-[1_1_200px] tracking-normal [overflow-wrap:anywhere]" aria-labelledby="ac-email-l">{{ $user->email }}</span>
                                        <x-bs-admin::button variant="outline" color="secondary" id="ac-em-open" wire:click="openEmailChange" :disabled="$readOnly" :aria-describedby="$lockId">
                                            <x-bs-admin::icon name="ri-mail-settings" class="{{ $small }}" />{{ $t('em_open') }}
                                        </x-bs-admin::button>
                                    </div>
                                    <p class="ac-hint">{{ $t('email_hint') }}</p>
                                </div>
                            </div>
                            <div class="ac-foot">
                                <x-bs-admin::button wire:click="saveProfile" wire:loading.attr="disabled" wire:target="saveProfile" :disabled="$readOnly" :aria-describedby="$lockId">
                                    <x-bs-admin::icon name="ri-save-3" class="{{ $small }}" />
                                    <span wire:loading.remove wire:target="saveProfile">{{ $t('save_profile') }}</span>
                                    <span wire:loading wire:target="saveProfile">{{ $t('saving') }}</span>
                                </x-bs-admin::button>
                                <span x-cloak x-show="{{ $profileDirty }}">
                                    <x-bs-admin::button variant="ghost" wire:click="resetProfile">
                                        <x-bs-admin::icon name="ri-arrow-go-back" class="{{ $small }}" />{{ $t('discard') }}
                                    </x-bs-admin::button>
                                </span>
                                <x-bs-admin::saved-note>{{ $profileSavedAt !== '' ? $t('saved_at', ['time' => $profileSavedAt]) : '' }}</x-bs-admin::saved-note>
                                @if ($readOnly)
                                    <span class="ac-why"><x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $small }}" />{{ $t('ro_body') }}</span>
                                @endif
                            </div>
                        </section>
                    @endif

                    {{-- ─────────────── security ─────────────── --}}
                    @if ($tab === 'security')
                        {{-- «Kiểm tra bảo mật» (board 23): safest first, the same tasks as the account menu's reminder (SecurityCheck).
                             A task to do has its button (none in a support session, or while adding a passkey is locked); a done one reads «Đã xong».
                             The app and the recovery codes ask for the password: an account without one reads the reason in place of the button. --}}
                        <section class="ac-card" aria-labelledby="ac-h-chk">
                            <div class="ac-ch">
                                <h2 class="ac-h3" id="ac-h-chk">{{ $t('chk_title') }}</h2>
                                @if ($checkTodo === 0)
                                    <span class="ac-chip" data-t="ok"><x-bs-admin::icon name="ri-shield-check" class="{{ $small }}" />{{ $t('chk_safe') }}</span>
                                @else
                                    <span class="ac-chip" data-t="{{ $checkWarn ? 'warn' : 'info' }}"><x-bs-admin::icon name="ri-shield-flash" class="{{ $small }}" />{{ $t('chk_todo', ['count' => $checkTodo]) }}</span>
                                @endif
                            </div>
                            <div class="ac-cb">
                                <p class="ac-rule">{{ $t('chk_rule') }}</p>
                                <ul class="ac-chk" role="list">
                                    @foreach ($checkRows as $c)
                                        <li class="ac-chki" data-t="{{ $c['tone'] }}" data-chk="{{ $c['key'] }}" wire:key="chk-{{ $c['key'] }}">
                                            <x-bs-admin::icon :name="$c['icon']" class="ac-chkic" />
                                            <div class="ac-chkt">
                                                <b>{{ $c['name'] }}</b><span>{{ $c['desc'] }}</span>
                                                @if ($noPassword && ! $c['done'] && in_array($c['key'], ['app', 'codes'], true))
                                                    <span class="ac-why"><x-bs-admin::icon name="ri-lock-2" class="mt-0.5 {{ $small }}" />{{ $t('pk_why_no_password') }}</span>
                                                @endif
                                            </div>
                                            @if ($c['done'])
                                                <span class="ac-chkok"><x-bs-admin::icon name="ri-checkbox-circle-fill" class="{{ $small }}" />{{ $t('chk_done') }}</span>
                                            @elseif ($c['key'] === 'passkey' && $passkeyLock === null)
                                                <x-bs-admin::button size="sm" data-chk-btn="passkey" wire:click="openPasskeyAdd">{{ __('admin.sec_todo_passkey') }}</x-bs-admin::button>
                                            @elseif ($c['key'] === 'app' && ! $readOnly && ! $noPassword && $tfaStep === 0)
                                                {{-- not while the app is being set up below: starting again would make a new key the scanned code no longer matches --}}
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" data-chk-btn="app" wire:click="openDialog('enable')">{{ __('admin.sec_todo_app') }}</x-bs-admin::button>
                                            @elseif ($c['key'] === 'codes' && ! $readOnly && ! $noPassword)
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" data-chk-btn="codes" wire:click="openDialog('regen')">{{ $t('regen') }}</x-bs-admin::button>
                                            @elseif ($c['key'] === 'devices')
                                                <x-bs-admin::button size="sm" variant="ghost" data-chk-btn="devices" wire:click="$set('tab', 'sessions')">{{ $t('chk_dev_btn') }}</x-bs-admin::button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </section>

                        <section class="ac-card" aria-labelledby="ac-h-pw"
                                 x-data="{
                                     show: { cur: false, nw: false, cf: false },
                                     strength(p) {
                                         if (! p) return 0;
                                         if (p.length < {{ $passwordMin }}) return 1;
                                         let s = 1;
                                         if (p.length >= 14) s++;
                                         if (/\d/.test(p) && /[^\d]/.test(p)) s++;
                                         if (/[^\w\s]|_/.test(p) || (/[A-Z]/.test(p) && /[a-z]/.test(p))) s++;
                                         return Math.min(4, s);
                                     },
                                     labels: @js([1 => [$t('st_1'), $t('st_1_tip', ['min' => $passwordMin])], 2 => [$t('st_2'), $t('st_2_tip')], 3 => [$t('st_3'), $t('st_3_tip')], 4 => [$t('st_4'), $t('st_4_tip')]]),
                                 }">
                            <div class="ac-ch"><h2 class="ac-h3" id="ac-h-pw">{{ $t('pw_title') }}</h2></div>
                            <div class="ac-cb">
                                @if ($passwordChanged)
                                    <x-bs-admin::alert color="success" icon="ri-checkbox-circle">{{ $passwordOthers > 0 ? $t('pw_done_others', ['count' => $passwordOthers]) : $t('pw_done') }}</x-bs-admin::alert>
                                @endif
                                <div>
                                    <label class="ac-lab" for="ac-pw-cur">{{ $t('pw_current') }} <span class="font-bold text-danger-text" aria-hidden="true">*</span></label>
                                    <div class="ac-pw">
                                        <input id="ac-pw-cur" class="field" :type="show.cur ? 'text' : 'password'" type="password" autocomplete="current-password"
                                               wire:model="current_password" @disabled($readOnly || $noPassword)
                                               @error('current_password') aria-invalid="true" aria-describedby="ac-pw-cur-h" @enderror>
                                        <button type="button" @click="show.cur = ! show.cur" :aria-pressed="show.cur" @disabled($readOnly || $noPassword)
                                                aria-label="{{ $t('pw_show') }}" :title="show.cur ? @js($t('pw_hide')) : @js($t('pw_show'))">
                                            <x-bs-admin::icon name="ri-eye" class="{{ $glyph }}" x-show="! show.cur" />
                                            <x-bs-admin::icon name="ri-eye-off" class="{{ $glyph }}" x-show="show.cur" x-cloak />
                                        </button>
                                    </div>
                                    @error('current_password')
                                        <p class="ac-err" id="ac-pw-cur-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="ac-f2">
                                    <div>
                                        <label class="ac-lab" for="ac-pw-new">{{ $t('pw_new') }} <span class="font-bold text-danger-text" aria-hidden="true">*</span></label>
                                        <div class="ac-pw">
                                            <input id="ac-pw-new" class="field" :type="show.nw ? 'text' : 'password'" type="password" autocomplete="new-password"
                                                   wire:model="password" @disabled($readOnly || $noPassword)
                                                   @error('password') aria-invalid="true" @enderror aria-describedby="ac-pw-new-h ac-pw-new-s">
                                            <button type="button" @click="show.nw = ! show.nw" :aria-pressed="show.nw" @disabled($readOnly || $noPassword)
                                                    aria-label="{{ $t('pw_show') }}" :title="show.nw ? @js($t('pw_hide')) : @js($t('pw_show'))">
                                                <x-bs-admin::icon name="ri-eye" class="{{ $glyph }}" x-show="! show.nw" />
                                                <x-bs-admin::icon name="ri-eye-off" class="{{ $glyph }}" x-show="show.nw" x-cloak />
                                            </button>
                                        </div>
                                        <template x-if="$wire.password">
                                            <div>
                                                <div class="ac-meter" :data-s="strength($wire.password)" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
                                                <p class="ac-stx" id="ac-pw-new-s" :data-s="strength($wire.password)">
                                                    <span><strong x-text="labels[strength($wire.password)][0]"></strong> — <span x-text="labels[strength($wire.password)][1]"></span></span>
                                                </p>
                                            </div>
                                        </template>
                                        @error('password')
                                            <p class="ac-err" id="ac-pw-new-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                        @else
                                            {{-- the example of the usual hint has 20 letters, and 3–4 words are about as many: a longer password gets the hint of a sentence --}}
                                            <p class="ac-hint" id="ac-pw-new-h">{{ $passwordMin > 20 ? __('signup.page.field.password_hint', ['min' => $passwordMin]) : $t('pw_new_hint', ['min' => $passwordMin]) }}</p>
                                        @enderror
                                    </div>
                                    <div>
                                        <label class="ac-lab" for="ac-pw-cf">{{ $t('pw_confirm') }} <span class="font-bold text-danger-text" aria-hidden="true">*</span></label>
                                        <div class="ac-pw">
                                            <input id="ac-pw-cf" class="field" :type="show.cf ? 'text' : 'password'" type="password" autocomplete="new-password"
                                                   wire:model="password_confirmation" @disabled($readOnly || $noPassword)
                                                   @error('password_confirmation') aria-invalid="true" aria-describedby="ac-pw-cf-h" @enderror>
                                            <button type="button" @click="show.cf = ! show.cf" :aria-pressed="show.cf" @disabled($readOnly || $noPassword)
                                                    aria-label="{{ $t('pw_show') }}" :title="show.cf ? @js($t('pw_hide')) : @js($t('pw_show'))">
                                                <x-bs-admin::icon name="ri-eye" class="{{ $glyph }}" x-show="! show.cf" />
                                                <x-bs-admin::icon name="ri-eye-off" class="{{ $glyph }}" x-show="show.cf" x-cloak />
                                            </button>
                                        </div>
                                        @error('password_confirmation')
                                            <p class="ac-err" id="ac-pw-cf-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                                <p class="ac-rule flex items-start gap-1.5"><x-bs-admin::icon name="ri-information" class="mt-0.5 {{ $small }}" /><span>{{ $t('pw_others') }}</span></p>
                            </div>
                            <div class="ac-foot">
                                <x-bs-admin::button :wire:click="$noPassword ? null : 'changePassword'" wire:loading.attr="disabled" wire:target="changePassword" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$lockId ?? ($noPassword ? 'ac-pw-nopw' : null)">
                                    <x-bs-admin::icon name="ri-lock-password" class="{{ $small }}" />
                                    <span wire:loading.remove wire:target="changePassword">{{ $t('pw_submit') }}</span>
                                    <span wire:loading wire:target="changePassword">{{ $t('pw_submitting') }}</span>
                                </x-bs-admin::button>
                                @if ($readOnly)
                                    <span class="ac-why"><x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $small }}" />{{ $t('ro_body') }}</span>
                                @elseif ($noPassword)
                                    <span class="ac-why" id="ac-pw-nopw"><x-bs-admin::icon name="ri-lock-2" class="mt-0.5 {{ $small }}" />{{ $t('pk_why_no_password') }}</span>
                                @endif
                            </div>
                        </section>

                        <section class="ac-card" aria-labelledby="ac-h-tfa" data-jump="ac-h-tfa">
                            <div class="ac-ch">
                                <h2 class="ac-h3" id="ac-h-tfa" data-jump-focus tabindex="-1">{{ $t('tfa_title') }}</h2>
                                @if ($twoFactorOn)
                                    <span class="ac-chip" data-t="ok"><x-bs-admin::icon name="ri-shield-check" class="{{ $small }}" />{{ $t('tfa_on') }}</span>
                                @else
                                    <span class="ac-chip" data-t="warn"><x-bs-admin::icon name="ri-shield" class="{{ $small }}" />{{ $t('tfa_off') }}</span>
                                @endif
                                @if ($keepsAuthenticator)
                                    <span class="ac-chip" data-t="brand"><x-bs-admin::icon name="ri-lock-2" class="{{ $small }}" />{{ $t($staffAccount ? 'tfa_plat_chip' : 'tfa_site_chip') }}</span>
                                @endif
                            </div>
                            <div class="ac-cb">
                                <p class="ac-rule text-text">{{ $t('tfa_intro') }}</p>

                                @if (! $twoFactorOn && $tfaStep === 0)
                                    <div class="ac-tfa">
                                        <div><div class="ac-sub">{{ $t('tfa_need') }}</div><p class="ac-rule">{{ $t('tfa_need_body') }}</p></div>
                                        <x-bs-admin::button :wire:click="$tfaDialog('enable')" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$tfaWhy">
                                            <x-bs-admin::icon name="ri-shield-keyhole" class="{{ $small }}" />{{ $t('tfa_start') }}
                                        </x-bs-admin::button>
                                    </div>
                                @elseif (! $twoFactorOn && $tfaStep === 1 && $tfaQr)
                                    <div class="flex flex-col gap-3" x-data="{ copied: false }">
                                        <span class="ac-chip self-start" data-t="brand">{{ $t('tfa_step1') }}</span>
                                        <div class="flex flex-wrap items-start gap-4">
                                            <div class="ac-qr" role="img" aria-label="{{ $t('tfa_qr_label') }}">{!! $tfaQr !!}</div>
                                            <div class="flex min-w-0 flex-[1_1_240px] flex-col gap-2">
                                                <ol class="m-0 flex list-decimal flex-col gap-1 pl-5">
                                                    <li>{{ $t('tfa_scan_1') }}</li>
                                                    <li>{{ $t('tfa_scan_2') }}</li>
                                                    <li>{{ $t('tfa_scan_3') }}</li>
                                                </ol>
                                                <div class="ac-sub">{{ $t('tfa_key_label') }}</div>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="ac-mono">{{ $tfaKey }}</span>
                                                    <x-bs-admin::button variant="outline" color="secondary" size="sm"
                                                                        @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($tfaRawKey) }}).then(() => copied = true)">
                                                        <x-bs-admin::icon name="ri-file-copy" class="{{ $small }}" />
                                                        <span x-text="copied ? @js($t('copied')) : @js($t('tfa_copy_key'))">{{ $t('tfa_copy_key') }}</span>
                                                    </x-bs-admin::button>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="twoFactorNext">{{ $t('next') }}<x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" /></x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="cancelTwoFactor">{{ __('admin.cancel') }}</x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif (! $twoFactorOn && $tfaStep === 2)
                                    <div class="flex flex-col gap-3">
                                        <span class="ac-chip self-start" data-t="brand">{{ $t('tfa_step2') }}</span>
                                        <div class="max-w-80">
                                            <label class="ac-lab" for="ac-tfa-code">{{ $t('tfa_code_label') }}</label>
                                            <input id="ac-tfa-code" class="field ac-in ac-mono" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456"
                                                   wire:model="tfaCode" wire:keydown.enter="confirmTwoFactor" autofocus
                                                   @error('tfaCode') aria-invalid="true" @enderror aria-describedby="ac-tfa-h">
                                            @error('tfaCode')
                                                <p class="ac-err" id="ac-tfa-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                            @else
                                                <p class="ac-hint" id="ac-tfa-h">{{ $t('tfa_code_hint') }}</p>
                                            @enderror
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="confirmTwoFactor" wire:loading.attr="disabled" wire:target="confirmTwoFactor">
                                                <span wire:loading.remove wire:target="confirmTwoFactor">{{ $t('tfa_confirm') }}</span>
                                                <span wire:loading wire:target="confirmTwoFactor">{{ $t('checking') }}</span>
                                            </x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="twoFactorBack"><x-bs-admin::icon name="ri-arrow-left" class="{{ $small }}" />{{ $t('back') }}</x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn && $tfaStep === 3)
                                    <div class="flex flex-col gap-3" x-data="{ kept: false }">
                                        <span class="ac-chip self-start" data-t="ok"><x-bs-admin::icon name="ri-shield-check" class="{{ $small }}" />{{ $t('tfa_step3') }}</span>
                                        <div class="ac-al" data-k="warning"><x-bs-admin::icon name="ri-alert" class="mt-0.5 {{ $glyph }}" /><span>{{ $t('tfa_codes_warn') }}</span></div>
                                        @include('admin::partials.account-codes', ['codes' => $recoveryCodes, 'label' => $t('codes_label')])
                                        <label class="ac-check"><input type="checkbox" class="tick-box" x-model="kept"><span>{{ $t('codes_kept') }}</span></label>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="finishTwoFactor" x-bind:disabled="! kept" aria-describedby="ac-done-h">{{ $t('done') }}</x-bs-admin::button>
                                            <span class="ac-hint m-0" id="ac-done-h" x-show="! kept">{{ $t('codes_done_hint') }}</span>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn && $mvStep === 1)
                                    <div class="flex flex-col gap-3">
                                        <span class="ac-chip self-start" data-t="brand">{{ $t('mv_step1') }}</span>
                                        <p class="ac-rule">{{ $t('mv_step1_body') }}</p>
                                        <div class="flex max-w-96 flex-col gap-3">
                                            <div>
                                                <label class="ac-lab" for="ac-mv-pw">{{ $t('pw_current') }}</label>
                                                <input id="ac-mv-pw" class="field ac-in" type="password" autocomplete="current-password"
                                                       wire:model="mvPassword" wire:keydown.enter="checkMove"
                                                       @error('mvPassword') aria-invalid="true" aria-describedby="ac-mv-pw-h" @enderror>
                                                @error('mvPassword')
                                                    <p class="ac-err" id="ac-mv-pw-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div>
                                                <label class="ac-lab" for="ac-mv-old">{{ $t('mv_old_label') }}</label>
                                                <input id="ac-mv-old" class="field ac-in ac-mono" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="12" placeholder="123 456"
                                                       wire:model="mvOld" wire:keydown.enter="checkMove"
                                                       @error('mvOld') aria-invalid="true" @enderror aria-describedby="ac-mv-old-h">
                                                @error('mvOld')
                                                    <p class="ac-err" id="ac-mv-old-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                                @else
                                                    <p class="ac-hint" id="ac-mv-old-h">{{ $t('mv_old_hint') }}</p>
                                                @enderror
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="checkMove" wire:loading.attr="disabled" wire:target="checkMove">
                                                <span wire:loading.remove wire:target="checkMove">{{ $t('next') }}</span>
                                                <span wire:loading wire:target="checkMove">{{ $t('checking') }}</span>
                                                <x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" />
                                            </x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="cancelMove">{{ __('admin.cancel') }}</x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn && $mvStep === 2 && $mvQr)
                                    <div class="flex flex-col gap-3" x-data="{ copied: false }">
                                        <span class="ac-chip self-start" data-t="brand" id="ac-mv-s2" tabindex="-1">{{ $t('mv_step2') }}</span>
                                        <div class="flex flex-wrap items-start gap-4">
                                            <div class="ac-qr" role="img" aria-label="{{ $t('mv_qr_label') }}">{!! $mvQr !!}</div>
                                            <div class="flex min-w-0 flex-[1_1_240px] flex-col gap-2">
                                                <ol class="m-0 flex list-decimal flex-col gap-1 pl-5">
                                                    <li>{{ $t('mv_scan_1') }}</li>
                                                    <li>{{ $t('tfa_scan_2') }}</li>
                                                    <li>{{ $t('tfa_scan_3') }}</li>
                                                </ol>
                                                <div class="ac-sub">{{ $t('tfa_key_label') }}</div>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="ac-mono">{{ $mvKey }}</span>
                                                    <x-bs-admin::button variant="outline" color="secondary" size="sm"
                                                                        @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($mvRawKey) }}).then(() => copied = true)">
                                                        <x-bs-admin::icon name="ri-file-copy" class="{{ $small }}" />
                                                        <span x-text="copied ? @js($t('copied')) : @js($t('tfa_copy_key'))">{{ $t('tfa_copy_key') }}</span>
                                                    </x-bs-admin::button>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="moveNext">{{ $t('next') }}<x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" /></x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="cancelMove">{{ __('admin.cancel') }}</x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn && $mvStep === 3)
                                    <div class="flex flex-col gap-3">
                                        <span class="ac-chip self-start" data-t="brand">{{ $t('mv_step3') }}</span>
                                        <div class="max-w-80">
                                            <label class="ac-lab" for="ac-mv-new">{{ $t('mv_new_label') }}</label>
                                            <input id="ac-mv-new" class="field ac-in ac-mono" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456"
                                                   wire:model="mvNew" wire:keydown.enter="confirmMove"
                                                   @error('mvNew') aria-invalid="true" @enderror aria-describedby="ac-mv-new-h">
                                            @error('mvNew')
                                                <p class="ac-err" id="ac-mv-new-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                                            @else
                                                <p class="ac-hint" id="ac-mv-new-h">{{ $t('mv_new_hint') }}</p>
                                            @enderror
                                        </div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="confirmMove" wire:loading.attr="disabled" wire:target="confirmMove">
                                                <span wire:loading.remove wire:target="confirmMove">{{ $t('mv_confirm') }}</span>
                                                <span wire:loading wire:target="confirmMove">{{ $t('checking') }}</span>
                                            </x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="moveBack"><x-bs-admin::icon name="ri-arrow-left" class="{{ $small }}" />{{ $t('back') }}</x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" wire:click="cancelMove">{{ __('admin.cancel') }}</x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn && $mvStep === 4)
                                    <div class="flex flex-col gap-3">
                                        <div class="ac-al" data-k="success" id="ac-mv-done" tabindex="-1"><x-bs-admin::icon name="ri-checkbox-circle" class="mt-0.5 {{ $glyph }}" /><span>{{ $t('mv_done') }}</span></div>
                                        <p class="ac-rule">{{ $t($mvUsedRecovery ? 'mv_codes_left_used' : 'mv_codes_left', ['count' => $codesLeft]) }}</p>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button wire:click="finishMove">{{ $t('done') }}</x-bs-admin::button>
                                            <x-bs-admin::button variant="ghost" :wire:click="$tfaDialog('regen')" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$tfaWhy">
                                                <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ $t('regen') }}
                                            </x-bs-admin::button>
                                        </div>
                                    </div>
                                @elseif ($twoFactorOn)
                                    <div class="ac-tfa">
                                        <div><div class="ac-sub">{{ $t('tfa_since', ['date' => $twoFactorSince]) }}</div><p class="ac-rule">{{ $t('tfa_codes_left', ['count' => $codesLeft]) }}</p></div>
                                        <div class="ac-tfab flex flex-wrap items-center gap-2">
                                            <x-bs-admin::button variant="outline" color="secondary" :wire:click="$tfaDialog('regen')" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$tfaWhy">
                                                <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ $t('regen') }}
                                            </x-bs-admin::button>
                                            <x-bs-admin::button variant="outline" color="secondary" id="ac-mv-open" :wire:click="$noPassword ? null : 'openMove'" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$tfaWhy">
                                                <x-bs-admin::icon name="ri-smartphone" class="{{ $small }}" />{{ $t('mv_open') }}
                                            </x-bs-admin::button>
                                        </div>
                                    </div>
                                    @if ($keepsAuthenticator)
                                        <p class="ac-rule flex items-start gap-1.5"><x-bs-admin::icon name="ri-lock-2" class="mt-0.5 {{ $small }}" /><span>{{ $t($staffAccount ? 'tfa_plat_rule' : 'tfa_site_rule') }}</span></p>
                                    @else
                                    <div class="m-0 h-px bg-border"></div>
                                    <div class="ac-tfa">
                                        <div><div class="ac-sub">{{ $t('tfa_disable') }}</div><p class="ac-rule">{{ $t('tfa_disable_body') }}</p></div>
                                        <x-bs-admin::button variant="outline" color="danger" :wire:click="$tfaDialog('disable')" :disabled="$readOnly" :aria-disabled="$tfaDis" :aria-describedby="$tfaWhy">
                                            <x-bs-admin::icon name="ri-shield-cross" class="{{ $small }}" />{{ $t('tfa_disable') }}
                                        </x-bs-admin::button>
                                    </div>
                                    @endif
                                @endif
                                @if ($readOnly)
                                    <span class="ac-why"><x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $small }}" />{{ $t('ro_body') }}</span>
                                @elseif ($noPassword)
                                    <span class="ac-why" id="ac-tfa-nopw"><x-bs-admin::icon name="ri-lock-2" class="mt-0.5 {{ $small }}" />{{ $t('pk_why_no_password') }}</span>
                                @endif
                            </div>
                        </section>

                        {{-- passkeys on this host --}}
                        <section class="ac-card" aria-labelledby="ac-h-pk" data-jump="ac-h-pk">
                            {{-- the browser's side (admin-passkey.js, lazy part bsPasskey) on an empty element of its own, so the card's buttons never wait for its download --}}
                            <div hidden x-ignore wire:ignore.self data-bs-lazy="bsPasskey" x-data="bsPasskey"
                                 x-on:account-passkey-create.window="create($event.detail.options)"
                                 x-on:account-passkey-abort.window="abort()"
                                 x-on:account-passkey-signal.window="signal($event.detail.accepted)"></div>
                            <div class="ac-ch">
                                <h2 class="ac-h3" id="ac-h-pk" data-jump-focus tabindex="-1">{{ $t('pk_title') }}</h2>
                                @if ($passkeys !== [])
                                    <span class="ac-chip" data-t="ok"><x-bs-admin::icon name="ri-fingerprint" class="{{ $small }}" />{{ $t('pk_count', ['count' => count($passkeys)]) }}</span>
                                @else
                                    <span class="ac-chip"><x-bs-admin::icon name="ri-fingerprint" class="{{ $small }}" />{{ $t('pk_none_chip') }}</span>
                                @endif
                            </div>
                            <div class="ac-cb">
                                <p class="ac-rule text-text">{{ $t(! $passkeyAlone ? 'pk_intro' : ($platform ? 'pk_intro_first_console' : 'pk_intro_first')) }}</p>
                                <p class="ac-rule flex items-start gap-1.5"><x-bs-admin::icon name="ri-global" class="mt-0.5 {{ $small }}" /><span>{!! str_replace(':host', '<b>'.e($passkeyHost).'</b>', e($t('pk_host'))) !!}</span></p>
                                @if ($passkeyNoStep)
                                    <div class="ac-al" data-k="warning"><x-bs-admin::icon name="ri-information" class="mt-0.5 {{ $glyph }}" /><span>{{ $t($noPassword ? 'pk_no_step_no_password' : 'pk_no_step') }}</span></div>
                                @endif
                                @if ($pkUnsupported)
                                    <div class="ac-al" data-k="warning"><x-bs-admin::icon name="ri-alert" class="mt-0.5 {{ $glyph }}" /><span>{{ $t('pk_unsupported') }}</span></div>
                                @endif

                                @if ($passkeys !== [])
                                    <div role="list" aria-label="{{ $t('pk_list_label') }}">
                                        @foreach ($passkeys as $k)
                                            <div class="ac-ses" role="listitem" wire:key="pk-{{ $k['ulid'] }}">
                                                <span class="ac-sic" aria-hidden="true"><x-bs-admin::icon :name="$k['icon']" class="size-[calc(1.25rem+var(--user-text-boost))]" /></span>
                                                <div class="ac-sm">
                                                    <div class="ac-st">
                                                        <span class="ac-sn">{{ $k['name'] }}</span>
                                                        <span class="ac-chip"><x-bs-admin::icon :name="$k['synced'] ? 'ri-refresh' : 'ri-smartphone'" class="{{ $small }}" />{{ $k['synced'] ? $t('pk_sync') : $t('pk_local') }}</span>
                                                        @if ($k['ulid'] === $pkFresh)
                                                            <span class="ac-chip" data-t="ok"><x-bs-admin::icon name="ri-checkbox-circle-line" class="{{ $small }}" />{{ $t('pk_fresh') }}</span>
                                                        @endif
                                                    </div>
                                                    <span class="ac-rule">{{ $k['meta'] }}</span>
                                                </div>
                                                <div class="flex flex-nowrap gap-1.5">
                                                    <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="openPasskeyRename('{{ $k['ulid'] }}')"
                                                                        :disabled="$readOnly" :aria-describedby="$lockId" aria-label="{{ $t('pk_rename_label', ['name' => $k['name']]) }}">
                                                        <x-bs-admin::icon name="ri-edit" class="{{ $small }}" />{{ $t('pk_rename') }}
                                                    </x-bs-admin::button>
                                                    <x-bs-admin::button variant="outline" color="danger" size="sm" wire:click="openPasskeyRemove('{{ $k['ulid'] }}')"
                                                                        :disabled="$readOnly" :aria-describedby="$lockId" aria-label="{{ $t('pk_remove_label', ['name' => $k['name']]) }}">
                                                        <x-bs-admin::icon name="ri-delete-bin" class="{{ $small }}" />{{ $t('pk_remove') }}
                                                    </x-bs-admin::button>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <div class="ac-tfa">
                                        <div><div class="ac-sub">{{ $t('tfa_need') }}</div><p class="ac-rule">{{ $t('pk_need_body') }}</p></div>
                                    </div>
                                @endif

                                <div class="flex flex-wrap items-center gap-2">
                                    <x-bs-admin::button id="ac-pk-add" wire:click="openPasskeyAdd" :disabled="$passkeyLock !== null" aria-describedby="ac-pk-h">
                                        <x-bs-admin::icon name="ri-fingerprint" class="{{ $small }}" />{{ $t('pk_add') }}
                                    </x-bs-admin::button>
                                    <span class="ac-hint m-0" id="ac-pk-h">{{ $passkeyLock ?? $t('pk_add_hint', ['max' => \App\Modules\Identity\Passkeys\PasskeyService::MAX_PER_HOST, 'count' => $passkeyLeft]) }}</span>
                                </div>
                                @if ($keepsAuthenticator)
                                    <p class="ac-rule flex items-start gap-1.5"><x-bs-admin::icon name="ri-lock-2" class="mt-0.5 {{ $small }}" /><span>{{ $t($staffAccount ? 'pk_plat_rule' : 'pk_site_rule') }}</span></p>
                                @endif
                                @if ($readOnly)
                                    <span class="ac-why"><x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $small }}" />{{ $t('ro_body') }}</span>
                                @endif
                            </div>
                        </section>
                    @endif

                    {{-- ─────────────── signed-in devices ─────────────── --}}
                    @if ($tab === 'sessions')
                        @php $others = $deviceOthers; @endphp
                        <section class="ac-card" aria-labelledby="ac-h-ses">
                            <div class="ac-ch justify-between">
                                <h2 class="ac-h3" id="ac-h-ses">{{ $t('tab_sessions') }}</h2>
                                <x-bs-admin::button variant="outline" color="danger" size="sm"
                                                    wire:click="signOutOtherDevices" wire:loading.attr="disabled" wire:target="signOutOtherDevices"
                                                    :disabled="$readOnly || $others === 0" :aria-describedby="trim(($lockId ?? '').' ac-ses-why')">
                                    <x-bs-admin::icon name="ri-logout-box-r" class="{{ $small }}" />{{ $t('ses_out_all_btn') }}
                                </x-bs-admin::button>
                            </div>
                            <p class="ac-rule px-4 pt-3" id="ac-ses-why">{{ $others > 0 ? $t('ses_intro') : $t('ses_intro_none') }}</p>
                            <div role="list" class="mt-2">
                                @foreach ($devices as $d)
                                    <div class="ac-ses" role="listitem" wire:key="ses-{{ $d['key'] }}">
                                        <span class="ac-sic" aria-hidden="true"><x-bs-admin::icon :name="$d['icon']" class="size-[calc(1.25rem+var(--user-text-boost))]" /></span>
                                        <div class="ac-sm">
                                            <div class="ac-st">
                                                <span class="ac-sn">{{ $d['device'] }}</span>
                                                @if ($d['current'])
                                                    <span class="ac-chip" data-t="ok"><x-bs-admin::icon name="ri-checkbox-circle-line" class="{{ $small }}" />{{ $t('ses_this') }}</span>
                                                @endif
                                            </div>
                                            <span class="ac-rule">{{ $d['meta'] }}</span>
                                        </div>
                                        @unless ($d['current'])
                                            <x-bs-admin::button variant="outline" color="secondary" size="sm" class="ac-sb"
                                                                wire:click="signOutDevice('{{ $d['key'] }}')" wire:loading.attr="disabled" wire:target="signOutDevice"
                                                                :disabled="$readOnly" :aria-describedby="$lockId" aria-label="{{ $d['out'] }}">
                                                <x-bs-admin::icon name="ri-logout-box-r" class="{{ $small }}" />{{ $t('ses_out_btn') }}
                                            </x-bs-admin::button>
                                        @endunless
                                    </div>
                                @endforeach
                            </div>
                            @if ($others === 0)
                                <div class="ac-foot">
                                    <span class="ac-sv" data-k="ok"><x-bs-admin::icon name="ri-checkbox-circle-line" class="{{ $small }}" />{{ $t('ses_only_me') }}</span>
                                </div>
                            @endif
                        </section>
                    @endif

                    {{-- ─────────────── linked sign-in accounts ─────────────── --}}
                    @if ($tab === 'linked')
                        <section class="ac-card" aria-labelledby="ac-h-lk">
                            <div class="ac-ch"><h2 class="ac-h3" id="ac-h-lk">{{ $t('tab_linked') }}</h2></div>
                            <div class="ac-cb">
                                <p class="ac-rule">{{ $t($linkedStaff ? 'linked_intro_staff' : 'linked_intro') }}</p>
                                @if (request()->query('oauth') === 'connected')
                                    <x-bs-admin::alert color="success" icon="ri-checkbox-circle" role="status">{{ $t($linkedStaff ? 'linked_done_staff' : 'linked_done') }}</x-bs-admin::alert>
                                @elseif ($oauthError = $errors->first('oauth') ?: \App\Modules\Admin\Support\OAuthError::messageFor(request()->query('oauth_error')))
                                    <x-bs-admin::alert color="warning" icon="ri-error-warning">{{ $oauthError }}</x-bs-admin::alert>
                                @endif
                                @if ($providers === [])
                                    <p class="ac-rule">{{ $t('linked_none') }}</p>
                                @else
                                    <div class="ac-card overflow-hidden" aria-describedby="{{ $lockId }}">
                                        <div class="px-4 py-1.5">
                                            @foreach ($providers as $p)
                                                {{-- no password to ask for: «Liên kết» is off and the line under the name says why --}}
                                                <div class="ac-lrow">
                                                    <x-bs-admin::icon :name="$providerIcons[$p['key']] ?? 'ri-links'" class="size-6 text-text-strong" />
                                                    <div class="flex min-w-0 flex-col gap-0.5">
                                                        <div class="flex flex-wrap items-center gap-2">
                                                            <span class="font-semibold text-text-strong">{{ $p['label'] }}</span>
                                                            <span class="ac-chip" @if ($p['linked']) data-t="ok" @endif>{{ $p['linked'] ? $t('linked_yes') : $t('linked_no') }}</span>
                                                        </div>
                                                        <span class="ac-rule" id="ac-lk-{{ $p['key'] }}">
                                                            {{ match (true) {
                                                                $p['linked'] => $t('linked_meta', ['email' => $p['email'], 'since' => $p['since']]),
                                                                $p['noPassword'] => $t('pk_why_no_password'),
                                                                default => $t($linkedStaff ? 'linked_meta_no_staff' : 'linked_meta_no', ['provider' => $p['label']]),
                                                            } }}
                                                        </span>
                                                    </div>
                                                    <div>
                                                        @if ($p['linked'])
                                                            <x-bs-admin::button variant="outline" color="danger" size="sm"
                                                                                wire:click="openDialog('unlink', '{{ $p['key'] }}')"
                                                                                :disabled="$readOnly || $p['lastWay']" :title="$p['lastWay'] ? $t('linked_last_way') : null">
                                                                <x-bs-admin::icon name="ri-link-unlink-m" class="{{ $small }}" />{{ $t('unlink') }}
                                                            </x-bs-admin::button>
                                                        @elseif ($readOnly || $p['noPassword'])
                                                            <x-bs-admin::button variant="outline" color="secondary" size="sm" disabled
                                                                                :title="$p['noPassword'] ? $t('pk_why_no_password') : null" aria-describedby="ac-lk-{{ $p['key'] }}">
                                                                <x-bs-admin::icon name="ri-link" class="{{ $small }}" />{{ $t('link') }}
                                                            </x-bs-admin::button>
                                                        @else
                                                            <x-bs-admin::button variant="outline" color="secondary" size="sm" wire:click="openDialog('link', '{{ $p['key'] }}')">
                                                                <x-bs-admin::icon name="ri-link" class="{{ $small }}" />{{ $t('link') }}
                                                            </x-bs-admin::button>
                                                            @if ($platform)
                                                                {{-- a form post with the CSRF token: only this page can start a console link, once the password was right --}}
                                                                <form method="POST" action="{{ route('platform.oauth.start', ['provider' => $p['key']]) }}" class="hidden"
                                                                      x-on:account-link-start.window="$event.detail.provider === '{{ $p['key'] }}' && $el.submit()">
                                                                    @csrf
                                                                </form>
                                                            @endif
                                                        @endif
                                                    </div>
                                                </div>
                                                @if ($p['lastWay'])
                                                    <p class="ac-hint mb-2 ml-10">{{ $t('linked_last_way') }}</p>
                                                @endif
                                            @endforeach
                                        </div>
                                        @unless ($linkedStaff)
                                            <div class="ac-lnote"><x-bs-admin::icon name="ri-magic" class="mt-0.5 {{ $small }}" /><span>{{ $t('linked_auto') }}</span></div>
                                        @endunless
                                    </div>
                                @endif
                            </div>
                        </section>
                    @endif

                    {{-- ─────────────── preferences ─────────────── --}}
                    @if ($tab === 'prefs')
                        <section class="ac-card" aria-labelledby="ac-h-ui">
                            <div class="ac-ch">
                                <h2 class="ac-h3" id="ac-h-ui">{{ $t('ui_title') }}</h2>
                                <x-bs-admin::saved-note wire:loading.class="invisible" wire:target="setScheme, setTextSize, resetTextSize, setMotion, setContrast">{{ $savedNote === 'ui' ? $t('applied') : '' }}</x-bs-admin::saved-note>
                            </div>
                            <div class="ac-cb">
                                <p class="ac-rule">{{ $t('ui_intro') }}</p>
                                <fieldset class="m-0 min-w-0 border-0 p-0">
                                    <legend class="ac-lab p-0">{{ $t('lang') }}</legend>
                                    <div class="ac-langs">
                                        @foreach ($locales as $locale)
                                            <label class="ac-opt">
                                                <input type="radio" class="tick-box" name="ac-uil" value="{{ $locale['code'] }}" @checked($prefs['locale'] === $locale['code'])
                                                       wire:click="setLocale('{{ $locale['code'] }}')" @disabled($readOnly)>
                                                <img src="{{ asset('images/admin/flags/'.$locale['code'].'.svg') }}" alt="" width="22" height="22">
                                                <span lang="{{ $locale['code'] }}" class="font-medium text-text-strong">{{ $locale['label'] }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                    <p class="ac-hint">{{ $t('lang_hint') }}</p>
                                </fieldset>
                                <div class="ac-f2">
                                    <div class="flex min-w-0 flex-col gap-2">
                                        <span class="ac-lab m-0" id="ac-l-sch">{{ $t('scheme') }}</span>
                                        <div class="seg" role="group" aria-labelledby="ac-l-sch">
                                            @foreach (['light' => ['ri-sun', $t('scheme_light')], 'dark' => ['ri-moon', $t('scheme_dark')], 'auto' => ['ri-computer', $t('scheme_auto')]] as $value => [$icon, $label])
                                                <button type="button" aria-pressed="{{ $prefs['scheme'] === $value ? 'true' : 'false' }}"
                                                        class="inline-flex items-center justify-center gap-1.5" wire:click="setScheme('{{ $value }}')" @disabled($readOnly)>
                                                    <x-bs-admin::icon :name="$icon" class="{{ $small }}" />{{ $label }}
                                                </button>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div class="fs-box flex min-w-0 flex-col gap-2">
                                        <span class="ac-lab m-0" id="ac-l-fs">{{ $t('text_size') }}</span>
                                        <div class="seg fs-four" role="group" aria-labelledby="ac-l-fs" aria-describedby="ac-fs-h">
                                            @foreach (['md' => $t('fs_md'), 'lg' => $t('fs_lg'), 'xl' => $t('fs_xl'), 'xxl' => $t('fs_xxl')] as $value => $label)
                                                <button type="button" aria-pressed="{{ $prefs['textSize'] === $value ? 'true' : 'false' }}"
                                                        wire:click="setTextSize('{{ $value }}')" @disabled($readOnly)>{{ $label }}</button>
                                            @endforeach
                                        </div>
                                        <p class="ac-hint m-0" id="ac-fs-h">{{ $t('fs_hint') }}</p>
                                        {{-- only while the size in use is not the website's; pressed, it leaves and the size now chosen takes focus --}}
                                        @if ($prefs['textSize'] !== $prefs['siteTextSize'])
                                            <div>
                                                <x-bs-admin::button variant="ghost" :disabled="$readOnly" aria-describedby="ac-l-fs"
                                                                    x-on:click="const box = $el.closest('.fs-box'); $wire.resetTextSize().then(() => $nextTick(() => box.querySelector('[aria-pressed=true]')?.focus()))">
                                                    <x-bs-admin::icon name="ri-arrow-go-back" class="{{ $small }}" />{{ $t('fs_reset') }}
                                                </x-bs-admin::button>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="flex min-w-0 flex-col gap-2">
                                        <span class="ac-lab m-0" id="ac-l-mo">{{ $t('motion') }}</span>
                                        <div class="seg" role="group" aria-labelledby="ac-l-mo" aria-describedby="ac-mo-h">
                                            @foreach (['auto' => $t('motion_auto'), 'reduce' => $t('motion_reduce')] as $value => $label)
                                                <button type="button" aria-pressed="{{ $prefs['motion'] === $value ? 'true' : 'false' }}"
                                                        wire:click="setMotion('{{ $value }}')" @disabled($readOnly)>{{ $label }}</button>
                                            @endforeach
                                        </div>
                                        <p class="ac-hint m-0" id="ac-mo-h">{{ $t('motion_hint') }}</p>
                                    </div>
                                    {{-- High contrast: the switch shows what <html data-contrast> paints, which theme-boot
                                         may have set from the device (no choice yet), so its state lives in the browser and
                                         follows every change of that attribute; the server only saves the choice. --}}
                                    <div class="flex min-w-0 flex-col gap-2">
                                        <div class="ac-sw flex items-center justify-between gap-3" wire:ignore
                                             x-data="{ hc: {{ $prefs['contrast'] === 'high' ? 'true' : 'false' }}, watch: null,
                                                       read() { this.hc = document.documentElement.getAttribute('data-contrast') === 'high' },
                                                       init() { this.read(); this.watch = new MutationObserver(() => this.read()); this.watch.observe(document.documentElement, { attributes: true, attributeFilter: ['data-contrast'] }) },
                                                       destroy() { this.watch?.disconnect() } }">
                                            <span class="min-w-0">
                                                <span class="ac-lab" id="ac-l-hc">{{ $t('contrast') }} · <span x-text="hc ? @js($t('contrast_on')) : @js($t('contrast_off'))">{{ $prefs['contrast'] === 'high' ? $t('contrast_on') : $t('contrast_off') }}</span></span>
                                                <span class="ac-hint">{{ $t('contrast_hint') }}</span>
                                            </span>
                                            <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $prefs['contrast'] === 'high' ? 'true' : 'false' }}"
                                                    x-bind:aria-checked="hc ? 'true' : 'false'" aria-labelledby="ac-l-hc"
                                                    x-on:click="hc = ! hc; $wire.setContrast(hc ? 'high' : 'normal').catch(() => read())" @disabled($readOnly)></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <section class="ac-card" aria-labelledby="ac-h-ntf" data-jump="ac-h-ntf">
                            <div class="ac-ch">
                                <h2 class="ac-h3" id="ac-h-ntf" data-jump-focus tabindex="-1">{{ $t('ntf_title') }}</h2>
                                <x-bs-admin::saved-note wire:loading.class="invisible" wire:target="setNotification">{{ $savedNote === 'ntf' ? $t('applied') : '' }}</x-bs-admin::saved-note>
                            </div>
                            <div class="ac-cb">
                                <p class="ac-rule">{{ $t('ntf_intro') }}</p>
                                @if ($readOnly)
                                    <p class="ac-why"><x-bs-admin::icon name="ri-user-shared" class="mt-0.5 {{ $small }}" /><span>{{ $t('ntf_ro') }}</span></p>
                                @endif
                                @if ($platform)
                                    <div class="ac-al" data-k="info" role="note"><x-bs-admin::icon name="ri-information" class="mt-0.5 {{ $glyph }}" /><span>{{ $t('ntf_platform') }}</span></div>
                                @else
                                <div class="ac-nt" role="table" aria-label="{{ $t('ntf_table') }}">
                                    <div class="ac-nt-hd" role="row">
                                        <span role="columnheader">{{ $t('ntf_kind') }}</span>
                                        <span role="columnheader">{{ $t('ntf_in_app') }}</span>
                                        <span role="columnheader">{{ $t('ntf_mail') }}</span>
                                        <span role="columnheader">Zalo</span>
                                    </div>
                                    @foreach ($noticeGroups as $group)
                                        <div class="ac-nt-g" role="row">
                                            <span role="rowheader"><x-bs-admin::icon :name="$groupIcons[$group['group']]" class="{{ $small }}" />{{ $t('ntf_group_'.$group['group']) }}</span>
                                        </div>
                                        @foreach ($group['rows'] as $row)
                                            @php($label = $t('ntf_k_'.str_replace('.', '_', $row['kind'])))
                                            <div class="ac-nt-r" role="row" wire:key="ntf-{{ $row['kind'] }}">
                                                <div class="flex min-w-0 flex-col gap-0.5" role="cell">
                                                    <span class="ac-nt-l">{{ $label }}</span>
                                                    <span class="ac-nt-d">{{ $t('ntf_d_'.str_replace('.', '_', $row['kind'])) }}</span>
                                                    @if ($row['locked'])
                                                        <span class="ac-nt-lk"><x-bs-admin::icon name="ri-lock" class="mt-0.5 {{ $small }}" />{{ $t('ntf_locked') }}</span>
                                                    @endif
                                                </div>
                                                @foreach (['in_app' => [$row['inApp'], $t('ntf_in_app')], 'mail' => [$row['mail'], $t('ntf_mail')]] as $channel => [$on, $channelLabel])
                                                    <div class="ac-nt-c" role="cell">
                                                        @if ($on === null)
                                                            <span class="ac-nt-s"><span class="ac-nt-cl">{{ $channelLabel }} · </span>{{ $t('later') }}</span>
                                                        @else
                                                            <span class="ac-nt-s"><span class="ac-nt-cl">{{ $channelLabel }} · </span>{{ $row['locked'] ? $t('ntf_always') : ($on ? $t('ntf_state_on') : $t('ntf_state_off')) }}</span>
                                                            <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $on ? 'true' : 'false' }}"
                                                                    aria-label="{{ $channelLabel }}: {{ $label }}"
                                                                    @if ($row['locked']) disabled
                                                                    @else wire:click="setNotification('{{ $row['kind'] }}', '{{ $channel }}', {{ $on ? 'false' : 'true' }})" @disabled($readOnly)
                                                                    @endif></button>
                                                        @endif
                                                    </div>
                                                @endforeach
                                                <div class="ac-nt-z" role="cell">{{ $t('later') }}</div>
                                            </div>
                                        @endforeach
                                    @endforeach
                                </div>
                                <p class="ac-nt-zm"><x-bs-admin::icon name="ri-chat-3" class="{{ $small }}" />{{ $t('ntf_zalo_later') }}</p>
                                <p class="ac-hint m-0">{{ $t('ntf_mail_now') }}</p>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                    <span class="ac-hint m-0 min-w-0 flex-[1_1_13.75rem]">{{ $t('ntf_kept') }}</span>
                                    <x-bs-admin::button variant="ghost" :href="route('admin.notifications')">
                                        <x-bs-admin::icon name="ri-notification-3" class="{{ $small }}" />{{ $t('ntf_open_page') }}
                                    </x-bs-admin::button>
                                </div>
                                @endif
                            </div>
                        </section>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- turn two-factor on · regenerate codes · turn it off · link or unlink a provider · add, rename or remove a passkey · change the sign-in email --}}
    <x-bs-admin::modal model="dialogOpen" dismiss="dismissDialog" size="md" :close-label="__('admin.close')">
        <x-slot:heading>
            @if ($dialog === 'enable')
                {{ $t('dlg_enable_title') }}
            @elseif ($dialog === 'disable')
                {{ $t('dlg_disable_title') }}
            @elseif ($dialog === 'regen')
                {{ $t('dlg_regen_title') }}
            @elseif ($dialog === 'codes')
                {{ $t('dlg_codes_title') }}
            @elseif ($dialog === 'link')
                {{ $t('dlg_link_title', ['provider' => collect($providers)->firstWhere('key', $dialogProvider)['label'] ?? $dialogProvider]) }}
            @elseif ($dialog === 'unlink')
                {{ $t('dlg_unlink_title', ['provider' => collect($providers)->firstWhere('key', $dialogProvider)['label'] ?? $dialogProvider]) }}
            @elseif ($dialog === 'pkAdd')
                {{ $t('pk_add') }}
            @elseif ($dialog === 'pkRen')
                {{ $t('dlg_pk_ren_title') }}
            @elseif ($dialog === 'pkDel')
                {{ $t('dlg_pk_del_title') }}
            @elseif ($dialog === 'email')
                {{ $t('em_title') }}
            @endif
        </x-slot:heading>

        @if ($dialog === 'enable' || $dialog === 'disable' || $dialog === 'regen' || $dialog === 'link')
            @php($dlgAction = ['enable' => 'startTwoFactor', 'disable' => 'disableTwoFactor', 'regen' => 'regenerateRecoveryCodes', 'link' => 'linkProvider'][$dialog])
            <div class="flex items-start gap-3">
                <span class="ac-dic" @if ($dialog === 'disable') data-k="danger" @endif>
                    <x-bs-admin::icon :name="['enable' => 'ri-shield-keyhole', 'disable' => 'ri-shield-cross', 'regen' => 'ri-refresh', 'link' => 'ri-link'][$dialog]" class="size-5" />
                </span>
                {{-- the console has no bell: its link is told by email only --}}
                <p class="ac-rule">{{ $t($dialog === 'link' && $platform ? 'dlg_link_body_console' : 'dlg_'.$dialog.'_body') }}</p>
            </div>
            <div>
                <label class="ac-lab" for="ac-dlg-pw">{{ $t('dlg_pw') }}</label>
                <div class="ac-pw">
                    <input id="ac-dlg-pw" class="field" type="password" autocomplete="current-password" autofocus
                           wire:model="confirmPassword" wire:keydown.enter="{{ $dlgAction }}"
                           @if ($dialog === 'link') wire:loading.attr="disabled" wire:target="linkProvider" @endif
                           @error('confirmPassword') aria-invalid="true" aria-describedby="ac-dlg-h" @enderror>
                </div>
                @error('confirmPassword')
                    <x-bs-admin::field-error class="ac-err" id="ac-dlg-h">{{ $message }}</x-bs-admin::field-error>
                @enderror
            </div>
        @elseif ($dialog === 'codes')
            <p class="ac-rule">{{ $t('dlg_codes_body') }}</p>
            <div class="ac-al" data-k="warning">{{ $t('dlg_codes_warn') }}</div>
            @include('admin::partials.account-codes', ['codes' => $recoveryCodes, 'label' => $t('codes_label_new')])
        @elseif ($dialog === 'unlink')
            @php($providerLabel = collect($providers)->firstWhere('key', $dialogProvider)['label'] ?? $dialogProvider)
            <div class="flex items-start gap-3">
                <span class="ac-dic" data-k="danger"><x-bs-admin::icon name="ri-link-unlink-m" class="size-5" /></span>
                <div class="flex flex-col gap-2">
                    <p class="ac-rule">{{ $t('dlg_unlink_body', ['provider' => $providerLabel]) }}</p>
                    <p class="ac-hint m-0">{{ $t('dlg_unlink_note') }}</p>
                </div>
            </div>
        @elseif ($dialog === 'pkAdd' || $dialog === 'pkRen' || $dialog === 'pkDel')
            {{-- passkeys: add (1/3 password · 2/3 the browser's prompt · 3/3 name), rename (name), remove (confirm) --}}
            <div class="flex items-start gap-3">
                <span class="ac-dic" @if ($dialog === 'pkDel') data-k="danger" @endif>
                    <x-bs-admin::icon :name="['pkAdd' => 'ri-fingerprint', 'pkRen' => 'ri-edit', 'pkDel' => 'ri-delete-bin'][$dialog]" class="size-5" />
                </span>
                <p class="ac-rule">{{ $dialog === 'pkAdd' ? $t(['ask' => 'dlg_pk_add_ask', 'wait' => 'dlg_pk_add_wait'][$pkStep] ?? 'dlg_pk_add_name') : $t($dialog === 'pkRen' ? 'dlg_pk_ren_body' : 'dlg_pk_del_body') }}</p>
            </div>
            @if ($pkStep === 'ask')
                <div>
                    <label class="ac-lab" for="ac-dlg-pw">{{ $t('dlg_pw') }}</label>
                    <div class="ac-pw">
                        <input id="ac-dlg-pw" class="field" type="password" autocomplete="current-password" autofocus
                               wire:model="confirmPassword" wire:keydown.enter="passkeyOptions"
                               @error('confirmPassword') aria-invalid="true" aria-describedby="ac-dlg-h" @enderror>
                    </div>
                    @error('confirmPassword')
                        <p class="ac-err" id="ac-dlg-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                    @enderror
                </div>
            @elseif ($pkStep === 'wait')
                {{-- a browser that could not make one may have opened no dialog to close: its own line says so --}}
                @if ($pkError !== 'failed')
                    <div class="ac-al" data-k="info" role="note"><x-bs-admin::icon name="ri-fingerprint" class="mt-0.5 {{ $glyph }}" /><span>{{ $pkWaiting ? $t('pk_wait') : $t('pk_wait_closed') }}</span></div>
                @endif
                @if ($pkError !== '')
                    <p class="ac-err" id="ac-pk-err"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $t('pk_err_'.$pkError) }}</p>
                @endif
            @elseif ($pkStep === 'name')
                <div>
                    <label class="ac-lab" for="ac-pk-name">{{ $t('pk_name_label') }}</label>
                    <input id="ac-pk-name" class="field ac-in" maxlength="{{ \App\Modules\Admin\Livewire\Account::PASSKEY_NAME_MAX }}" autofocus
                           wire:model="pkName" wire:keydown.enter="savePasskeyName"
                           @error('pkName') aria-invalid="true" @enderror aria-describedby="ac-pk-name-h">
                    @error('pkName')
                        <p class="ac-err" id="ac-pk-name-h"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 {{ $small }}" />{{ $message }}</p>
                    @else
                        <p class="ac-hint" id="ac-pk-name-h">{{ $t('pk_name_hint') }}</p>
                    @enderror
                </div>
            @elseif ($pkStep === 'confirm' && $passkeyTarget !== null)
                @if ($passkeyConnections > 0)
                    <x-bs-admin::alert color="warning" icon="ri-plug" role="note">{{ trans_choice('admin.account.dlg_pk_del_connections', $passkeyConnections) }}</x-bs-admin::alert>
                @endif
                <p class="ac-rule">{{ $t('dlg_pk_del_text', ['name' => $passkeyTarget['name'], 'host' => $passkeyHost, 'provider' => $passkeyTarget['provider'] ?? $t('pk_provider_unknown')]) }}</p>
            @endif
        @elseif ($dialog === 'email')
            {{-- «Đổi email đăng nhập», three steps: 1 the new address + the password · 2 «Xác nhận là bạn» (the
                 authenticator app or a recovery code when two-step sign-in is on, else a code mailed to the current
                 address) · 3 the code mailed to the new address. «Quay lại» in steps 2 and 3 starts again at step 1,
                 keeping the address. The server moves focus to each step's field and to a field it refused. --}}
            @php($emRecovery = $emailFactor === 'app' && $emailUseRecovery)
            {{-- the step line never says a code was sent when none was ($emailNotSent); while the hourly number of code mails is used up the hint says from when one can be ($emailCapText) --}}
            @php($emStepText = match ($emailStep) { 1 => $t('em_step1'), 2 => $emailFactor === 'app' ? $t('em_step2_app') : $t($emailNoCode ? 'em_step2_mail_none' : ($emailNotSent ? 'em_step2_mail_cap' : 'em_step2_mail'), ['email' => $emailSentTo]), 3 => $t($emailNoCode ? 'em_step3_none' : ($emailNotSent ? 'em_step3_cap' : 'em_step3'), ['email' => $emailSentTo]), default => '' })
            <div class="flex items-start gap-3">
                <span class="ac-dic"><x-bs-admin::icon name="ri-mail-settings" class="size-5" /></span>
                <p class="ac-rule">{{ $emStepText }}</p>
            </div>
            @if ($emailStep === 1)
                <div>
                    <label class="ac-lab" for="ac-em-new">{{ $t('em_new_label') }}</label>
                    <input id="ac-em-new" class="field ac-in" type="email" inputmode="email" autocomplete="email" placeholder="ten@congty.vn" autofocus
                           wire:model.live.blur="newEmail" wire:keydown.enter="startEmailChange"
                           @error('newEmail') aria-invalid="true" aria-describedby="ac-em-new-h" @enderror>
                    @error('newEmail')
                        <x-bs-admin::field-error class="ac-err" id="ac-em-new-h">{{ $message }}</x-bs-admin::field-error>
                    @enderror
                </div>
                <div>
                    <label class="ac-lab" for="ac-em-pw">{{ $t('pw_current') }}</label>
                    <div class="ac-pw">
                        <input id="ac-em-pw" class="field" type="password" autocomplete="current-password"
                               wire:model="emailPassword" wire:keydown.enter="startEmailChange"
                               @error('emailPassword') aria-invalid="true" aria-describedby="ac-em-pw-h" @enderror>
                    </div>
                    @error('emailPassword')
                        <x-bs-admin::field-error class="ac-err" id="ac-em-pw-h">{{ $message }}</x-bs-admin::field-error>
                    @enderror
                </div>
                <p class="ac-rule">{{ $twoFactorOn ? $t('em_next_app') : $t('em_next_mail') }}</p>
            @elseif ($emailStep === 2)
                <div>
                    @if ($emailFactor === 'app')
                        <label class="ac-lab" for="ac-em-f">{{ $emRecovery ? $t('em_rc_label') : $t('em_app_label') }}</label>
                        <input id="ac-em-f" class="field ac-in ac-mono max-w-[220px]" inputmode="{{ $emRecovery ? 'text' : 'numeric' }}" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false"
                               maxlength="{{ $emRecovery ? 12 : 7 }}" placeholder="{{ $emRecovery ? 'ABCD-2345' : '123 456' }}"
                               wire:model="emailFactorCode" wire:keydown.enter="verifyEmailFactor"
                               @error('emailFactorCode') aria-invalid="true" @enderror aria-describedby="ac-em-f-h">
                    @else
                        <label class="ac-lab" for="ac-em-f">{{ $t('em_mail_label') }}</label>
                        <input id="ac-em-f" class="field ac-in ac-mono max-w-[220px]" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456"
                               wire:model="emailFactorCode" wire:keydown.enter="verifyEmailFactor"
                               @error('emailFactorCode') aria-invalid="true" @enderror aria-describedby="ac-em-f-h">
                    @endif
                    {{-- hint and error carry their own wire:key: the error goes in as a new node, so the shared error line's alert is read out --}}
                    @error('emailFactorCode')
                        <x-bs-admin::field-error class="ac-err" id="ac-em-f-h" wire:key="ac-em-f-error">{{ $message }}</x-bs-admin::field-error>
                    @else
                        <p class="ac-hint" id="ac-em-f-h" wire:key="ac-em-f-hint">@if ($emailFactor === 'app'){{ $emRecovery ? $t('em_rc_hint') : $t('em_app_hint') }}@elseif ($emailCapText !== null)<x-bs-admin::icon name="ri-time" class="inline size-[1.15em] align-[-0.125em]" /> {{ $emailCapText }}@else{{ $t($emailNoCode ? 'em_no_code' : 'em_mail_hint') }}@endif</p>
                    @enderror
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($emailFactor === 'app')
                        <x-bs-admin::button variant="ghost" size="sm" wire:click="toggleEmailRecovery" wire:loading.attr="disabled" wire:target="toggleEmailRecovery">
                            <x-bs-admin::icon :name="$emRecovery ? 'ri-smartphone' : 'ri-key-2'" class="{{ $small }}" />{{ $emRecovery ? $t('em_use_app') : $t('em_use_rc') }}
                        </x-bs-admin::button>
                    @else
                        <x-bs-admin::button variant="ghost" size="sm" wire:click="resendEmailCode" wire:loading.attr="disabled" wire:target="resendEmailCode">
                            <x-bs-admin::icon name="ri-mail-send" class="{{ $small }}" />
                            <span wire:loading.remove wire:target="resendEmailCode">{{ $t('em_resend') }}</span>
                            <span wire:loading wire:target="resendEmailCode">{{ $t('em_sending') }}</span>
                        </x-bs-admin::button>
                    @endif
                </div>
            @elseif ($emailStep === 3)
                <div>
                    <label class="ac-lab" for="ac-em-code">{{ $t('em_mail_label') }}</label>
                    <input id="ac-em-code" class="field ac-in ac-mono max-w-[220px]" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456"
                           wire:model="emailCode" wire:keydown.enter="confirmEmailChange"
                           @error('emailCode') aria-invalid="true" @enderror aria-describedby="ac-em-code-h">
                    @error('emailCode')
                        <x-bs-admin::field-error class="ac-err" id="ac-em-code-h" wire:key="ac-em-code-error">{{ $message }}</x-bs-admin::field-error>
                    @else
                        <p class="ac-hint" id="ac-em-code-h" wire:key="ac-em-code-hint">@if ($emailCapText !== null)<x-bs-admin::icon name="ri-time" class="inline size-[1.15em] align-[-0.125em]" /> {{ $emailCapText }}@else{{ $t($emailNoCode ? 'em_no_code' : 'em_mail_hint') }}@endif</p>
                    @enderror
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-bs-admin::button variant="ghost" size="sm" wire:click="resendEmailCode" wire:loading.attr="disabled" wire:target="resendEmailCode">
                        <x-bs-admin::icon name="ri-mail-send" class="{{ $small }}" />{{ $t('em_resend') }}
                    </x-bs-admin::button>
                </div>
            @endif
        @endif

        <x-slot:footer>
            @if ($dialog === 'email')
                @if ($emailStep === 1)
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="cancelEmailChange">{{ __('admin.cancel') }}</x-bs-admin::button>
                    <x-bs-admin::button wire:click="startEmailChange" wire:loading.attr="disabled" wire:target="startEmailChange">
                        <x-bs-admin::icon name="ri-send-plane" class="{{ $small }}" />
                        <span wire:loading.remove wire:target="startEmailChange">{{ $t('next') }}</span>
                        <span wire:loading wire:target="startEmailChange">{{ $t('em_checking') }}</span>
                    </x-bs-admin::button>
                @else
                    <x-bs-admin::button variant="outline" color="secondary" wire:click="backEmailChange">
                        <x-bs-admin::icon name="ri-arrow-left" class="{{ $small }}" />{{ $t('back') }}
                    </x-bs-admin::button>
                    @if ($emailStep === 2)
                        <x-bs-admin::button wire:click="verifyEmailFactor" wire:loading.attr="disabled" wire:target="verifyEmailFactor">
                            <span wire:loading.remove wire:target="verifyEmailFactor">{{ $t('next') }}</span>
                            <span wire:loading wire:target="verifyEmailFactor">{{ $t('em_checking') }}</span>
                            <x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" />
                        </x-bs-admin::button>
                    @else
                        <x-bs-admin::button wire:click="confirmEmailChange" wire:loading.attr="disabled" wire:target="confirmEmailChange">
                            <span wire:loading.remove wire:target="confirmEmailChange">{{ $t('em_confirm') }}</span>
                            <span wire:loading wire:target="confirmEmailChange">{{ $t('em_confirming') }}</span>
                        </x-bs-admin::button>
                    @endif
                @endif
            @elseif ($dialog === 'codes')
                <x-bs-admin::button wire:click="closeDialog">{{ $t('done') }}</x-bs-admin::button>
            @elseif ($dialog === 'pkAdd' || $dialog === 'pkRen' || $dialog === 'pkDel')
                <x-bs-admin::button variant="outline" color="secondary" wire:click="closeDialog">{{ $dialog === 'pkAdd' && $pkStep === 'name' ? $t('pk_skip') : __('admin.cancel') }}</x-bs-admin::button>
                @if ($pkStep === 'ask')
                    <x-bs-admin::button wire:click="passkeyOptions" wire:loading.attr="disabled" wire:target="passkeyOptions">
                        <x-bs-admin::icon name="ri-fingerprint" class="{{ $small }}" />
                        <span wire:loading.remove wire:target="passkeyOptions">{{ $t('next') }}</span>
                        <span wire:loading wire:target="passkeyOptions">{{ $t('checking') }}</span>
                    </x-bs-admin::button>
                @elseif ($pkStep === 'wait')
                    <x-bs-admin::button wire:click="passkeyRetry" :disabled="$pkWaiting">
                        <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ $pkWaiting ? $t('pk_waiting') : $t('pk_retry') }}
                    </x-bs-admin::button>
                @elseif ($pkStep === 'name')
                    <x-bs-admin::button wire:click="savePasskeyName" wire:loading.attr="disabled" wire:target="savePasskeyName">
                        <x-bs-admin::icon name="ri-save-3" class="{{ $small }}" />{{ $dialog === 'pkAdd' ? $t('pk_save') : $t('pk_save_name') }}
                    </x-bs-admin::button>
                @elseif ($pkStep === 'confirm')
                    <x-bs-admin::button color="danger" wire:click="removePasskey" wire:loading.attr="disabled" wire:target="removePasskey">
                        <x-bs-admin::icon name="ri-delete-bin" class="{{ $small }}" />
                        <span wire:loading.remove wire:target="removePasskey">{{ $t('pk_remove_go') }}</span>
                        <span wire:loading wire:target="removePasskey">{{ $t('pk_removing') }}</span>
                    </x-bs-admin::button>
                @endif
            @else
                {{-- while the password for a link is checked the dialog waits: «Hủy» is off too --}}
                <x-bs-admin::button variant="outline" color="secondary" wire:click="closeDialog" wire:loading.attr="disabled" wire:target="linkProvider">{{ __('admin.cancel') }}</x-bs-admin::button>
                @if ($dialog === 'enable')
                    <x-bs-admin::button wire:click="startTwoFactor" wire:loading.attr="disabled" wire:target="startTwoFactor">
                        {{ $t('next') }}<x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" />
                    </x-bs-admin::button>
                @elseif ($dialog === 'disable')
                    <x-bs-admin::button color="danger" wire:click="disableTwoFactor" wire:loading.attr="disabled" wire:target="disableTwoFactor">
                        <x-bs-admin::icon name="ri-shield-cross" class="{{ $small }}" />{{ $t('tfa_disable') }}
                    </x-bs-admin::button>
                @elseif ($dialog === 'regen')
                    <x-bs-admin::button wire:click="regenerateRecoveryCodes" wire:loading.attr="disabled" wire:target="regenerateRecoveryCodes">
                        <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ $t('dlg_regen_go') }}
                    </x-bs-admin::button>
                @elseif ($dialog === 'link')
                    <x-bs-admin::button wire:click="linkProvider" wire:loading.attr="disabled" wire:target="linkProvider">
                        <span wire:loading.remove wire:target="linkProvider">{{ $t('next') }}</span>
                        <span wire:loading wire:target="linkProvider">{{ $t('checking') }}</span>
                        <x-bs-admin::icon name="ri-arrow-right" class="{{ $small }}" />
                    </x-bs-admin::button>
                @elseif ($dialog === 'unlink')
                    <x-bs-admin::button color="danger" wire:click="unlinkProvider" wire:loading.attr="disabled" wire:target="unlinkProvider">
                        <x-bs-admin::icon name="ri-link-unlink-m" class="{{ $small }}" />{{ $t('unlink') }}
                    </x-bs-admin::button>
                @endif
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :seq="$toastSeq" />
</div>
