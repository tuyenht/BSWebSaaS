@php
    use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
    use App\Modules\Admin\Support\SupportSignIn;
    use Illuminate\Support\Number;

    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $chosenName = $chosen['name'] ?? '';
    $form = $lock === '' && ! $busy;
    $capped = $memberTotal > count($members);
    $memDesc = trim(($capped ? 'sup-mem-cap ' : '').'sup-mem-h');
    $reasonMissing = $tried && trim($reason) === '';
    // what the box says after a try the server refused (the lock and a missing reason have their own lines)
    $said = $failure === '' ? null : [
        'text' => __($failure === 'rate_limited' ? 'admin.support.start_rate_limited' : 'admin.support.'.$failure),
        'more' => __('admin.support.start_more_'.$failure),
    ];
    $mark = "\u{E000}";
    $noticeWrap = explode($mark, __('admin.support.start_notice', ['notice' => $mark]), 2);
@endphp
{{-- One box for the website list and the website page. A page opens it with $dispatch('open-support-start', { ulid }). --}}
<div x-on:open-support-start.window="$wire.open($event.detail.ulid)" data-support-start>
    <x-bs-admin::modal model="isOpen" size="wide"
        :title="__('admin.support.start_title')"
        :subtitle="$siteName !== '' ? ($siteHost !== '' ? $siteName.' · '.$siteHost : $siteName) : null"
        :close-label="__('admin.support.start_close_aria')">
        @if ($siteUlid !== '')
            @if ($said !== null && ! $busy)
                <x-bs-admin::alert color="danger" icon="ri-close-circle" wire:loading.remove wire:target="submit">
                    <b>{{ $said['text'] }}</b>
                    <p class="m-0 mt-1">{{ $said['more'] }}</p>
                </x-bs-admin::alert>
            @endif

            @if ($lock !== '')
                <x-bs-admin::alert color="warning" icon="ri-lock" role="note" id="sup-why">
                    <b>{{ __('admin.support.'.$lock) }}</b>
                    <p class="m-0 mt-1">{{ __('admin.support.start_lock_more_'.$lock) }}</p>
                </x-bs-admin::alert>
            @endif

            {{-- while the link is being made the form gives way to this line (the browser shows it at the click) --}}
            @if ($busy || $form)
                <div role="status" aria-live="polite" class="flex items-center gap-2.5 rounded-md bg-surface-muted p-4 text-body"
                     @unless ($busy) wire:loading.flex wire:target="submit" @endunless>
                    <x-bs-admin::icon name="ri-loader-4" class="size-[calc(1.25rem+var(--user-text-boost))] shrink-0 animate-spin text-primary-text motion-reduce:animate-none" />
                    <span class="[overflow-wrap:anywhere]">{{ __('admin.support.start_busy', ['site' => $siteName, 'member' => $chosenName]) }}</span>
                </div>
            @endif

            @if ($form)
                <div class="contents" wire:loading.remove wire:target="submit">
                    <fieldset class="m-0 flex min-w-0 flex-col gap-2 border-0 p-0" aria-describedby="{{ $memDesc }}">
                        <legend class="mb-2 p-0 text-body font-medium text-text-strong">
                            {{ __('admin.support.start_member') }} <span class="text-danger-text" aria-hidden="true">*</span>
                        </legend>
                        {{-- below 600 the box is a sheet that scrolls as a whole, so the list does not scroll inside it --}}
                        <div role="radiogroup" aria-label="{{ __('admin.support.start_member') }}" aria-invalid="{{ $failure === 'member_invalid' ? 'true' : 'false' }}"
                             class="flex flex-col overflow-visible rounded-md border border-border min-[600px]:max-h-58 min-[600px]:overflow-auto">
                            @foreach ($members as $m)
                                <label wire:key="sup-m-{{ $m['ulid'] }}"
                                       class="flex min-h-13 shrink-0 cursor-pointer items-center gap-3 border-b border-border px-3 py-2 last:border-b-0 hover:bg-surface-hover has-checked:bg-primary-text/6 motion-safe:transition-colors">
                                    <input type="radio" name="sup-member" value="{{ $m['ulid'] }}" wire:model.live="member" class="m-0 size-4.5 shrink-0 accent-primary-text">
                                    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <b class="text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $m['name'] }}</b>
                                        <span class="text-small text-text-muted [overflow-wrap:anywhere]">{{ __('admin.support.start_member_line', ['roles' => $m['roles'], 'email' => $m['email']]) }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @if ($failure === 'member_invalid')
                            <x-bs-admin::field-error>{{ __('admin.support.member_invalid') }}</x-bs-admin::field-error>
                        @endif
                        @if ($capped)
                            <p id="sup-mem-cap" class="m-0 text-small text-text-muted">{{ __('admin.support.start_member_cap', ['n' => $num($memberTotal), 'cap' => $num(StartDialog::MEMBER_CAP)]) }}</p>
                        @endif
                        <p id="sup-mem-h" class="m-0 text-small text-text-muted">{{ __('admin.support.start_member_hint') }}</p>
                    </fieldset>

                    <div x-data="{ empty: {{ trim($reason) === '' ? 'true' : 'false' }} }">
                        <label for="sup-reason" class="mb-1.5 block text-body font-medium text-text-strong">
                            {{ __('admin.support.start_reason') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('admin.support.start_required') }}</span>
                        </label>
                        <textarea id="sup-reason" wire:model="reason" maxlength="{{ StartDialog::REASON_MAX }}" rows="3"
                            placeholder="{{ __('admin.support.start_reason_placeholder') }}" aria-describedby="sup-reason-h"
                            x-on:input="empty = $el.value.trim() === ''"
                            :aria-invalid="{{ $reasonMissing ? 'true' : 'false' }} && empty ? 'true' : 'false'"
                            class="field block min-h-22 w-full resize-y rounded border border-border-input bg-surface px-3 py-2 text-body text-text-strong placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text"></textarea>
                        @if ($reasonMissing)
                            <x-bs-admin::field-error x-show="empty" class="mt-1.5">{{ __('admin.support.reason_required') }}</x-bs-admin::field-error>
                        @endif
                        <div id="sup-reason-h" class="mt-1 flex justify-between gap-2 text-caption text-text-muted">
                            <span>{{ __('admin.support.start_reason_shown') }}</span>
                            <span class="shrink-0 tabular-nums" x-text="($wire.reason ?? '').length + '/{{ StartDialog::REASON_MAX }}'">{{ mb_strlen($reason) }}/{{ StartDialog::REASON_MAX }}</span>
                        </div>
                    </div>

                    <div>
                        <div id="sup-min-l" class="mb-1.5 text-body font-medium text-text-strong">{{ __('admin.support.start_minutes') }}</div>
                        {{-- a radio group: one stop for Tab, the arrow keys move the choice --}}
                        <div class="seg" role="radiogroup" aria-labelledby="sup-min-l"
                             x-data="{ move(d) { const b = [...$el.querySelectorAll('[role=radio]')]; const n = b[(b.indexOf(document.activeElement) + d + b.length) % b.length]; n.focus(); n.click(); } }"
                             x-on:keydown.right.prevent="move(1)" x-on:keydown.down.prevent="move(1)"
                             x-on:keydown.left.prevent="move(-1)" x-on:keydown.up.prevent="move(-1)">
                            @foreach (SupportSignIn::DURATIONS as $n)
                                <button type="button" role="radio" aria-checked="{{ $minutes === $n ? 'true' : 'false' }}" tabindex="{{ $minutes === $n ? '0' : '-1' }}"
                                        wire:click="pickMinutes({{ $n }})">{{ __('admin.support.start_minutes_n', ['n' => $n]) }}</button>
                            @endforeach
                        </div>
                        @if ($failure === 'duration_invalid')
                            <x-bs-admin::field-error class="mt-1.5">{{ __('admin.support.duration_invalid') }}</x-bs-admin::field-error>
                        @endif
                        <p class="m-0 mt-1.5 text-small text-text-muted">{{ __('admin.support.start_minutes_hint') }}</p>
                    </div>

                    <x-bs-admin::alert color="info" icon="ri-file-shield-2" role="note">
                        <b>{{ __('admin.support.start_log_title') }}</b>
                        <p class="m-0 mt-1 [overflow-wrap:anywhere]">{{ $noticeWrap[0] }}{{ $noticeBefore }}<span x-text="($wire.reason ?? '').trim() || '…'">{{ trim($reason) !== '' ? trim($reason) : '…' }}</span>{{ $noticeAfter }}{{ $noticeWrap[1] ?? '' }}</p>
                        <p class="m-0 mt-1">{{ __('admin.support.start_limits') }}</p>
                    </x-bs-admin::alert>
                </div>
            @endif
        @endif

        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()" autofocus>{{ __('admin.cancel') }}</x-bs-admin::button>
            @if ($siteUlid !== '')
                @if ($lock !== '' || $busy)
                    <x-bs-admin::button color="primary" aria-disabled="true" :aria-describedby="$lock !== '' ? 'sup-why' : null" data-support-submit>
                        <x-bs-admin::icon :name="$lock !== '' ? 'ri-lock' : 'ri-loader-4'" @class(['size-4', 'animate-spin motion-reduce:animate-none' => $lock === '']) />
                        <span>{{ $lock !== '' ? __('admin.support.start_submit', ['n' => $minutes]) : __('admin.support.start_opening') }}</span>
                    </x-bs-admin::button>
                @else
                    <x-bs-admin::button color="primary" wire:click="submit" wire:loading.attr="aria-disabled" wire:target="submit" data-support-submit>
                        <x-bs-admin::icon name="ri-login-box" class="size-4" wire:loading.remove wire:target="submit" />
                        <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="submit" />
                        <span wire:loading.remove wire:target="submit">{{ __('admin.support.start_submit', ['n' => $minutes]) }}</span>
                        <span wire:loading wire:target="submit">{{ __('admin.support.start_opening') }}</span>
                    </x-bs-admin::button>
                @endif
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
