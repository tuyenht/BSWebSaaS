@php
    use App\Modules\Admin\Livewire\ConsentNoticeSettings;
    use App\Modules\Admin\Support\Locales;
    use App\Modules\Shared\Support\Cast;
    use App\Modules\Storefront\Tracking\Consent\ConsentNotices;

    // «Thông báo cookie» (board c-dong-y-cookie, sections 5 and 5b): words per language on the left,
    // the note, the versions and the 30-day choices on the right (stacked on a narrow frame).
    $glyph = 'size-[min(1.5rem,calc(1rem+var(--user-text-boost)))] shrink-0';
    $small = 'size-[min(1.5rem,calc(0.8125rem+var(--user-text-boost)))] shrink-0';
    $card = 'rounded-md border border-border-strong bg-surface shadow-card';
    $lab = 'mb-1.5 mt-3 block text-caption font-semibold text-text-strong';
    $why = 'mt-2 flex items-start gap-1.5 text-caption leading-normal text-text-muted';
    $btn = 'hit-area inline-flex min-h-control items-center gap-1.5 rounded-md border px-3.5 text-caption font-semibold transition-colors';
    $btnOutline = $btn.' border-border-strong bg-surface text-text hover:border-primary-text';
    $btnPrimary = $btn.' border-primary bg-primary text-on-primary hover:brightness-95';
    $btnLocked = $btn.' cursor-not-allowed border-border bg-surface-muted text-text-muted';
    $ver = 'flex flex-col rounded-md border border-border';
    $verRow = 'flex justify-between gap-2 border-t border-border-soft px-3 py-2.5 first:border-t-0 text-caption';
    $pill = 'shrink-0 self-start whitespace-nowrap rounded-full bg-success-soft px-2 py-0.5 text-caption font-semibold text-success-text';
    // the languages the screen opened with: its tabs ($many counts one switched on since)
    $multi = count($langs) > 1;
    $tabName = Locales::label($tab);
    $defaults = ConsentNotices::defaultText($tab);
    // words the server has not seen yet are the open language's
    $dirtyNames = implode(', ', array_map(fn (string $l): string => Locales::label($l), $dirty === [] ? [$tab] : $dirty));
    $locked = $dirty === [] || $conflict !== null;
    $border = fn (string $part, bool $bad): string => $bad ? 'border-danger-text' : (isset($cmp[$part]) ? 'border-warning-text ring-1 ring-inset ring-warning-text' : 'border-border-input');
    $describes = fn (string $part, bool $bad): string => trim(($bad ? 'cn-'.$part.'-err ' : '').(isset($old[$part]) ? 'cn-'.$part.'-old ' : '').(isset($cmp[$part]) ? 'cn-'.$part.'-cmp' : ''));
    // an empty field whose earlier default the website still shows names no words of its own
    $hint = fn (string $part): string => isset($old[$part]) ? Cast::string(__('admin.int.cn.by_default')) : $defaults[$part];
    $pillPart = 'max-w-[50%] shrink-0 self-start rounded-full bg-info-soft px-2 py-0.5 text-right text-caption font-semibold text-info-text';
    $gone = 'shrink-0 self-start whitespace-nowrap text-text-muted';
@endphp
{{-- data-unsaved-skip: the block guards its own words (bsConsentLeave); the page's save bar around it does not count them --}}
<section class="{{ $card }} @container/cn" aria-labelledby="cn-heading" data-unsaved-skip
         x-data
         x-on:cn-first-error.window="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())"
         x-on:cn-compared="$nextTick(() => ($el.querySelector('#cn-loaded') ?? $el.querySelector('#cn-conflict') ?? $el.querySelector('#cn-done'))?.focus())">
    {{-- leave guard and preview: lazy part, reads the redrawn [data-cn-dirty] span --}}
    <div x-ignore wire:ignore.self data-bs-lazy="bsConsentLeave"
         x-data="bsConsentLeave(@js(['title' => __('admin.int.cn.leave_title'), 'discard' => __('admin.int.cn.leave_discard'), 'stay' => __('admin.int.cn.leave_stay')]))">
        <span hidden data-cn-dirty="{{ $dirty === [] ? '0' : '1' }}" data-cn-body="{{ __('admin.int.cn.leave_body', ['langs' => $dirtyNames]) }}"></span>
    </div>

    <div class="flex items-center gap-2.5 border-b border-border-soft px-5 py-4">
        <x-bs-admin::icon name="ri-shield-check" class="{{ $glyph }} text-primary-text" />
        <h2 id="cn-heading" class="text-[calc(0.9375rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.cn.title') }}</h2>
    </div>

    <div class="grid gap-5 px-5 py-4 @min-[45rem]/cn:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0">
            @if ($done !== '')
                <x-bs-admin::alert id="cn-done" tabindex="-1" color="success" icon="ri-checkbox-circle" role="status" class="mb-3">{{ $done }}</x-bs-admin::alert>
            @endif
            @if ($loaded !== null)
                <x-bs-admin::alert id="cn-loaded" tabindex="-1" color="warning" icon="ri-error-warning" role="status" class="mb-3">{{ $loaded['author'] !== ''
                    ? __('admin.int.cn.loaded', ['name' => $loaded['author'], 'n' => $loaded['version'], 'time' => $loaded['time'], 'next' => $next])
                    : __('admin.int.cn.loaded_anon', ['n' => $loaded['version'], 'time' => $loaded['time'], 'next' => $next]) }}</x-bs-admin::alert>
            @endif
            @if ($conflict !== null)
                <x-bs-admin::alert id="cn-conflict" tabindex="-1" color="danger" icon="ri-error-warning">{{ $conflict['author'] !== ''
                    ? __('admin.int.cn.conflict', ['name' => $conflict['author'], 'n' => $conflict['version'], 'time' => $conflict['time']])
                    : __('admin.int.cn.conflict_anon', ['n' => $conflict['version'], 'time' => $conflict['time']]) }}</x-bs-admin::alert>
                <button type="button" class="{{ $btnOutline }} mt-2" wire:click="reloadLatest" wire:loading.attr="aria-busy" wire:target="reloadLatest">
                    <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ __('admin.int.cn.reload_latest') }}
                </button>
            @endif
            @if ($failed !== '')
                <x-bs-admin::alert color="danger" icon="ri-error-warning" class="mt-2">{{ $failed }}</x-bs-admin::alert>
            @endif
            @if ($invalid > 0 && $errors->any())
                <x-bs-admin::alert color="danger" icon="ri-error-warning" class="mt-2">{{ __('admin.int.cn.invalid', ['count' => $invalid]) }}</x-bs-admin::alert>
            @endif

            @if ($multi)
                <div class="mt-2 flex flex-wrap gap-1 border-b border-border" role="tablist" aria-label="{{ __('admin.int.cn.title') }}"
                     x-on:keydown="if (! ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes($event.key)) return; const t = [...$el.querySelectorAll('[role=tab]')], i = t.indexOf(document.activeElement); if (i < 0) return; const k = $event.key, n = k === 'Home' ? 0 : k === 'End' ? t.length - 1 : (i + (k === 'ArrowRight' ? 1 : -1) + t.length) % t.length; $event.preventDefault(); t[n].focus(); t[n].click()">
                    @foreach ($langs as $l)
                        <button type="button" role="tab" id="cn-tab-{{ $l }}" wire:key="cn-tab-{{ $l }}" wire:click="selectTab(@js($l))"
                                aria-selected="{{ $l === $tab ? 'true' : 'false' }}" tabindex="{{ $l === $tab ? '0' : '-1' }}" aria-controls="cn-panel"
                                class="hit-area relative -mb-px inline-flex min-h-control items-center border-b-2 px-3.5 text-caption font-semibold {{ $l === $tab ? 'border-primary-text text-primary-text' : 'border-transparent text-text-muted hover:text-text' }}">
                            {{ Locales::label($l) }}
                            @if (in_array($l, $dirty, true))
                                <span class="ml-1.5 inline-block size-2 rounded-full bg-warning" aria-hidden="true"></span>
                                <span class="sr-only">{{ __('admin.int.cn.tab_changed') }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
                @if ($dirty !== [])
                    <p class="{{ $why }}"><x-bs-admin::icon name="ri-edit-2" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.tabs_note') }}</span></p>
                @endif
            @endif

            <div id="cn-panel" @if ($multi) role="tabpanel" aria-labelledby="cn-tab-{{ $tab }}" @endif wire:key="cn-panel-{{ $tab }}">
                {{-- the five fields are read-only while an answer that rewrites their words is on its way: words typed
                     meanwhile would be replaced by it --}}
                @foreach (['title', 'body'] as $part)
                    @php($key = 'text.'.$tab.'.'.$part)
                    <label for="cn-{{ $part }}" class="{{ $lab }}">{{ __('admin.int.cn.f_'.$part) }}</label>
                    @if ($part === 'body')
                        <textarea id="cn-{{ $part }}" rows="4" wire:model.live.blur="{{ $key }}" placeholder="{{ $hint($part) }}"
                                  wire:loading.attr="readonly" wire:target="translate,publish,reloadLatest,discard"
                                  class="field min-h-24 w-full rounded-md border bg-surface px-3 py-2.5 leading-normal {{ $border($part, $errors->has($key)) }}"
                                  @if ($errors->has($key)) aria-invalid="true" @endif
                                  @if ($describes($part, $errors->has($key)) !== '') aria-describedby="{{ $describes($part, $errors->has($key)) }}" @endif></textarea>
                    @else
                        <input id="cn-{{ $part }}" type="text" wire:model.live.blur="{{ $key }}" placeholder="{{ $hint($part) }}" autocomplete="off"
                               wire:loading.attr="readonly" wire:target="translate,publish,reloadLatest,discard"
                               class="field w-full rounded-md border bg-surface px-3 {{ $border($part, $errors->has($key)) }}"
                               @if ($errors->has($key)) aria-invalid="true" @endif
                               @if ($describes($part, $errors->has($key)) !== '') aria-describedby="{{ $describes($part, $errors->has($key)) }}" @endif>
                    @endif
                    @if (isset($old[$part]))
                        @include('admin::livewire.partials.consent-old-default', ['part' => $part, 'words' => $old[$part]])
                    @endif
                    @if (isset($cmp[$part]))
                        @include('admin::livewire.partials.consent-compare', ['part' => $part, 'entry' => $cmp[$part]])
                    @endif
                    @error($key)
                        <x-bs-admin::field-error id="cn-{{ $part }}-err" class="mt-1">{{ $message }}</x-bs-admin::field-error>
                        <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.blank_ok') }}</span></p>
                    @enderror
                @endforeach

                <label for="cn-policy" class="{{ $lab }}">{{ __('admin.int.cn.f_policy') }}</label>
                <select id="cn-policy" wire:model.live="policy"
                        class="field w-full rounded-md border bg-surface px-3 {{ $errors->has('policy') ? 'border-danger-text' : 'border-border-input' }}"
                        @if ($errors->has('policy')) aria-invalid="true" aria-describedby="cn-policy-err" @endif>
                    <option value="">{{ __('admin.int.cn.policy_auto') }}</option>
                    @foreach ($pages as $page)
                        <option value="{{ $page['ulid'] }}" wire:key="cn-page-{{ $page['ulid'] }}">{{ $page['label'] }}</option>
                    @endforeach
                </select>
                @error('policy')
                    <x-bs-admin::field-error id="cn-policy-err" class="mt-1">{{ $message }}</x-bs-admin::field-error>
                @enderror
                @if (count($pages) >= \App\Modules\Admin\Support\Settings\ChoosablePages::LIMIT)
                    <p class="mt-1 text-caption leading-normal text-text-muted" data-cn-policy-many>{{ __('admin.adv.lg.many', ['max' => \App\Modules\Admin\Support\Settings\ChoosablePages::LIMIT]) }}</p>
                @endif

                {{-- a legend's own top margin leaves no space above it: the fieldset carries it --}}
                <fieldset class="mt-3">
                    <legend class="{{ $lab }}">{{ __('admin.int.cn.f_buttons') }}</legend>
                    {{-- with words to compare, a narrow frame gives each button field its own line --}}
                    <div class="grid gap-2 {{ array_intersect_key($cmp, ['options' => 1, 'reject' => 1, 'accept' => 1]) === [] ? 'grid-cols-3' : 'grid-cols-1 @min-[30rem]/cn:grid-cols-3' }}">
                        @foreach (['options', 'reject', 'accept'] as $part)
                            @php($key = 'text.'.$tab.'.'.$part)
                            <div class="min-w-0">
                                <label for="cn-{{ $part }}" class="sr-only">{{ __('admin.int.cn.f_'.$part) }}</label>
                                <input id="cn-{{ $part }}" type="text" wire:model.live.blur="{{ $key }}" placeholder="{{ $hint($part) }}" autocomplete="off"
                                       wire:loading.attr="readonly" wire:target="translate,publish,reloadLatest,discard"
                                       class="field w-full rounded-md border bg-surface px-3 {{ $border($part, $errors->has($key)) }}"
                                       @if ($errors->has($key)) aria-invalid="true" @endif
                                       @if ($describes($part, $errors->has($key)) !== '') aria-describedby="{{ $describes($part, $errors->has($key)) }}" @endif>
                                @if (isset($cmp[$part]))
                                    @include('admin::livewire.partials.consent-compare', ['part' => $part, 'entry' => $cmp[$part]])
                                @endif
                            </div>
                        @endforeach
                    </div>
                    {{-- under the row: a button's field is too narrow to hold the line --}}
                    @foreach (['options', 'reject', 'accept'] as $part)
                        @if (isset($old[$part]))
                            @include('admin::livewire.partials.consent-old-default', ['part' => $part, 'words' => $old[$part]])
                        @endif
                        @error('text.'.$tab.'.'.$part)
                            <x-bs-admin::field-error id="cn-{{ $part }}-err" class="mt-1">{{ $message }}</x-bs-admin::field-error>
                        @enderror
                    @endforeach
                </fieldset>
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
                @if ($previewLock === null)
                    <a href="{{ route('admin.settings.integrations.consent-preview', ['locale' => $tab]) }}" wire:key="cn-preview" data-cn-preview target="_blank" rel="noopener" class="{{ $btnOutline }}">
                        <x-bs-admin::icon name="ri-eye" class="{{ $small }}" />{{ __('admin.int.cn.preview') }}
                    </a>
                @else
                    <button type="button" wire:key="cn-preview-locked" class="{{ $btnLocked }}" aria-disabled="true" aria-describedby="{{ $previewLock === 'off' ? 'cn-off-why' : 'cn-preview-why' }}">
                        <x-bs-admin::icon name="ri-eye-off" class="{{ $small }}" />{{ __('admin.int.cn.preview') }}
                    </button>
                @endif
                @if ($multi && $tab !== $langs[0])
                    {{-- one button in every state (focus kept while the AI works): busy or locked, a click does nothing --}}
                    <button type="button" id="cn-ai" wire:key="cn-ai" x-data="{ busy: false }"
                            class="{{ $ai === null ? $btnOutline : $btnLocked }} group/ai aria-busy:cursor-not-allowed aria-busy:border-border aria-busy:bg-surface-muted aria-busy:text-text-muted"
                            @if ($ai !== null) data-cn-locked aria-disabled="true" aria-describedby="cn-ai-why" @endif
                            x-bind:aria-busy="busy ? 'true' : null"
                            x-bind:aria-disabled="busy || $el.hasAttribute('data-cn-locked') ? 'true' : null"
                            x-on:click="if (busy || $el.hasAttribute('data-cn-locked')) return; busy = true; $wire.translate().catch(() => {}).finally(() => busy = false)">
                        <span class="contents group-aria-busy/ai:hidden"><x-bs-admin::icon :name="$ai === 'quota' ? 'ri-lock' : 'ri-translate-2'" class="{{ $small }}" />{{ __('admin.int.cn.ai', ['lang' => $sourceName]) }}</span>
                        <span class="hidden group-aria-busy/ai:contents"><x-bs-admin::icon name="ri-loader-4" class="{{ $small }}" />{{ __('admin.int.cn.ai_busy') }}</span>
                    </button>
                @endif
                {{-- one button in both states (focus kept across the redraw): locked, it points at the one line that
                     says why (board 5b): nothing changed, or a colleague's publish to reload first. A click first
                     sends the field just typed in, then asks only if it can publish; the number is read when asked. --}}
                <button type="button" wire:key="cn-publish" class="{{ $locked ? $btnLocked : $btnPrimary }}"
                        @if ($locked) aria-disabled="true" aria-describedby="{{ $conflict !== null ? 'cn-conflict' : 'cn-publish-why' }}" @endif
                        data-cn-confirm="{{ __('admin.int.cn.confirm_ok', ['n' => $next]) }}" data-cn-text="{{ $confirmText }}"
                        wire:loading.attr="aria-busy" wire:target="publish"
                        x-on:click="$wire.$commit().then(() => $el.getAttribute('aria-disabled') !== 'true' && $bsConfirm({ title: @js(__('admin.int.cn.confirm_title')), text: $el.dataset.cnText, confirm: $el.dataset.cnConfirm, cancel: @js(__('admin.cancel')), danger: false, icon: 'publish', closed: true }), () => false).then(ok => ok && $wire.publish())">
                    <x-bs-admin::icon name="ri-send-plane" class="{{ $small }}" />{{ __('admin.int.cn.publish') }}
                </button>
            </div>
            @if ($previewLock === 'home' || $previewLock === 'perm')
                <p id="cn-preview-why" class="{{ $why }}">
                    <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ $previewLock === 'home' ? __('admin.int.cn.preview_no_home', ['lang' => $tabName]) : __('admin.int.cn.preview_no_perm') }}</span>
                </p>
            @endif
            @if ($dirty === [])
                <p id="cn-publish-why" class="{{ $why }}">
                    <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.nothing') }}</span>
                </p>
            @endif
            @if ($multi && $tab !== $langs[0])
                <div wire:loading.flex wire:target="translate" class="{{ $why }}" role="status">
                    <x-bs-admin::icon name="ri-sparkling-2" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.ai_doing', ['lang' => $tabName]) }}</span>
                </div>
                @if ($ai !== null)
                    <p id="cn-ai-why" class="{{ $why }}" wire:loading.remove wire:target="translate">
                        <x-bs-admin::icon :name="$ai === 'paused' ? 'ri-time' : 'ri-information'" class="{{ $small }} mt-0.5" />
                        <span>{{ match ($ai) {
                            'off' => __('admin.int.cn.ai_off', ['lang' => $tabName]),
                            'paused' => __('admin.int.cn.ai_paused'),
                            default => $aiOut,
                        } }}</span>
                    </p>
                @elseif ($aiNote !== '')
                    <p class="{{ $why }}" role="alert" wire:loading.remove wire:target="translate">
                        <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ $aiNote }}</span>
                    </p>
                @endif
                {{-- drawn from the language's state now, so it goes when the language is switched on again --}}
                @if ($previewLock === 'off')
                    <div wire:loading.remove wire:target="translate">
                        <x-bs-admin::alert id="cn-off-why" color="danger" icon="ri-error-warning" class="mt-2">{{ __('admin.int.cn.ai_off_lang', ['lang' => $tabName]) }}</x-bs-admin::alert>
                        {{-- a real reload: with words not published the browser asks its own question first (admin-leave.js) --}}
                        <button type="button" class="{{ $btnOutline }} mt-2" x-on:click="$wire.keepDrafts().catch(() => {}).finally(() => window.location.reload())">
                            <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ __('admin.int.cn.reload_page') }}
                        </button>
                    </div>
                @endif
            @endif
        </div>

        <div class="min-w-0">
            <div class="flex items-start gap-2 rounded-md bg-info-soft px-3 py-2.5 text-caption leading-normal text-text">
                <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ __($many ? 'admin.int.cn.note_multi' : 'admin.int.cn.note') }}</span>
            </div>

            <h3 class="{{ $lab }}">{{ __('admin.int.cn.versions') }}</h3>
            <div class="{{ $ver }}">
                @forelse ($versions as $v)
                    <div class="{{ $verRow }}" wire:key="cn-ver-{{ $v['version'] }}">
                        <span>{{ $v['line'] }}</span>
                        <span class="{{ ['used' => $pill, 'part' => $pillPart, 'replaced' => $gone][$v['state']] }}">{{ $v['label'] }}</span>
                    </div>
                @empty
                    <div class="{{ $verRow }}">
                        <span>{{ __('admin.int.cn.ver_default') }}</span><span class="{{ $pill }}">{{ __('admin.int.cn.ver_in_use') }}</span>
                    </div>
                @endforelse
                @if ($versions !== [] && ($older === 0 || $onPlatform))
                    <div class="{{ $verRow }}">
                        <span>{{ __('admin.int.cn.ver_platform') }}</span><span class="{{ ['used' => $pill, 'part' => $pillPart, 'replaced' => $gone][$platform['state']] }}">{{ $platform['label'] }}</span>
                    </div>
                @endif
                @if ($older > 0)
                    <div class="{{ $verRow }} text-text-muted"><span>{{ __('admin.int.cn.ver_older', ['shown' => ConsentNoticeSettings::VERSIONS, 'count' => $older]) }}</span></div>
                @endif
            </div>
            @if ($versions === [])
                <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.ver_default_hint') }}</span></p>
            @endif

            <h3 class="{{ $lab }}">{{ __('admin.int.cn.shares') }}</h3>
            <div wire:init="loadShares">
                @if ($sharesFailed)
                    <x-bs-admin::alert color="danger" icon="ri-error-warning">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="flex-1">{{ __('admin.int.cn.shares_error') }}</span>
                            <button type="button" class="{{ $btnOutline }} shrink-0" wire:click="loadShares"><x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ __('admin.int.cn.reload') }}</button>
                        </div>
                    </x-bs-admin::alert>
                @elseif ($shares === null)
                    <div class="{{ $ver }}" aria-busy="true">
                        @foreach ([40, 46, 58] as $w)
                            <div class="{{ $verRow }}"><span class="block h-3 rounded bg-surface-muted" style="width: {{ $w }}%"></span><span class="block h-3 w-[12%] rounded bg-surface-muted"></span></div>
                        @endforeach
                        <span class="sr-only">{{ __('admin.int.cn.shares_loading') }}</span>
                    </div>
                @elseif ($shares['total'] === 0)
                    <p class="{{ $why }} mt-0"><x-bs-admin::icon name="ri-bar-chart" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.shares_empty') }}</span></p>
                @else
                    <div class="{{ $ver }}">
                        @foreach (['accepted', 'rejected', 'customized'] as $share)
                            <div class="{{ $verRow }}"><span>{{ __('admin.int.cn.sh_'.$share) }}</span><b>{{ $shares[$share] }}%</b></div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</section>
