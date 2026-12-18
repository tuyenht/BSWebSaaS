@php
    use App\Modules\Admin\Livewire\ConsentNoticeSettings;
    use App\Modules\Admin\Support\Locales;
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
    $btnPrimary = $btn.' border-admin-primary bg-admin-primary text-on-primary hover:brightness-95';
    $btnLocked = $btn.' cursor-not-allowed border-border bg-surface-muted text-text-muted';
    $ver = 'flex flex-col rounded-md border border-border';
    $verRow = 'flex justify-between gap-2 border-t border-border-soft px-3 py-2.5 first:border-t-0 text-caption';
    $pill = 'shrink-0 self-start whitespace-nowrap rounded-full bg-success-soft px-2 py-0.5 text-caption font-semibold text-success-text';
    $alertErr = 'flex items-start gap-2 rounded-md bg-danger-soft px-3 py-2.5 text-caption leading-normal text-danger-text';
    $multi = count($langs) > 1;
    $tabName = Locales::label($tab);
    $defaults = ConsentNotices::defaultText($tab);
    $dirtyNames = implode(', ', array_map(fn (string $l): string => Locales::label($l), $dirty));
@endphp
{{-- data-unsaved-skip: the block guards its own words (bsConsentLeave); the page's save bar around it does not count them --}}
<section class="{{ $card }} @container/cn" aria-labelledby="cn-title" data-unsaved-skip
         x-data
         x-on:cn-first-error.window="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())">
    {{-- leave guard: lazy part, reads the redrawn [data-cn-dirty] span --}}
    <div x-ignore wire:ignore.self data-bs-lazy="bsConsentLeave"
         x-data="bsConsentLeave(@js(['title' => __('admin.int.cn.leave_title'), 'discard' => __('admin.int.cn.leave_discard'), 'stay' => __('admin.int.cn.leave_stay')]))">
        <span hidden data-cn-dirty="{{ $dirty === [] ? '0' : '1' }}" data-cn-body="{{ __('admin.int.cn.leave_body', ['langs' => $dirtyNames]) }}"></span>
    </div>

    <div class="flex items-center gap-2.5 border-b border-border-soft px-5 py-4">
        <x-bs-admin::icon name="ri-shield-check" class="{{ $glyph }} text-primary-text" />
        <h2 id="cn-title" class="text-[calc(0.9375rem+var(--user-text-boost))] font-bold text-text-strong">{{ __('admin.int.cn.title') }}</h2>
    </div>

    <div class="grid gap-5 px-5 py-4 @min-[45rem]/cn:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="min-w-0">
            @if ($done !== '')
                <div class="mb-3 flex items-start gap-2 rounded-md bg-success-soft px-3 py-2.5 text-caption leading-normal text-success-text" role="status">
                    <x-bs-admin::icon name="ri-checkbox-circle" class="{{ $small }} mt-0.5" /><span>{{ $done }}</span>
                </div>
            @endif
            @if ($conflict !== null)
                <div class="{{ $alertErr }}" role="alert">
                    <x-bs-admin::icon name="ri-error-warning" class="{{ $small }} mt-0.5" />
                    <span>{{ $conflict['author'] !== ''
                        ? __('admin.int.cn.conflict', ['name' => $conflict['author'], 'n' => $conflict['version'], 'time' => $conflict['time']])
                        : __('admin.int.cn.conflict_anon', ['n' => $conflict['version'], 'time' => $conflict['time']]) }}</span>
                </div>
                <button type="button" class="{{ $btnOutline }} mt-2" wire:click="reloadLatest" wire:loading.attr="aria-busy" wire:target="reloadLatest">
                    <x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ __('admin.int.cn.reload_latest') }}
                </button>
            @endif
            @if ($failed !== '')
                <div class="{{ $alertErr }} mt-2" role="alert">
                    <x-bs-admin::icon name="ri-error-warning" class="{{ $small }} mt-0.5" /><span>{{ $failed }}</span>
                </div>
            @endif
            @if ($invalid > 0 && $errors->any())
                <div class="{{ $alertErr }} mt-2" role="alert">
                    <x-bs-admin::icon name="ri-error-warning" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.invalid', ['count' => $invalid]) }}</span>
                </div>
            @endif

            @if ($multi)
                <div class="mt-2 flex flex-wrap gap-1 border-b border-border" role="tablist" aria-label="{{ __('admin.int.cn.title') }}">
                    @foreach ($langs as $l)
                        <button type="button" role="tab" wire:key="cn-tab-{{ $l }}" wire:click="selectTab(@js($l))"
                                aria-selected="{{ $l === $tab ? 'true' : 'false' }}" aria-controls="cn-panel"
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

            <div id="cn-panel" @if ($multi) role="tabpanel" @endif wire:key="cn-panel-{{ $tab }}">
                @foreach (['title', 'body'] as $part)
                    @php($key = 'text.'.$tab.'.'.$part)
                    <label for="cn-{{ $part }}" class="{{ $lab }}">{{ __('admin.int.cn.f_'.$part) }}</label>
                    @if ($part === 'body')
                        <textarea id="cn-{{ $part }}" rows="4" wire:model.blur="{{ $key }}" placeholder="{{ $defaults[$part] }}"
                                  class="field min-h-24 w-full rounded-md border bg-surface px-3 py-2.5 leading-normal {{ $errors->has($key) ? 'border-danger-text' : 'border-border-input' }}"
                                  @if ($errors->has($key)) aria-invalid="true" aria-describedby="cn-{{ $part }}-err" @endif></textarea>
                    @else
                        <input id="cn-{{ $part }}" type="text" wire:model.blur="{{ $key }}" placeholder="{{ $defaults[$part] }}" autocomplete="off"
                               class="field w-full rounded-md border bg-surface px-3 {{ $errors->has($key) ? 'border-danger-text' : 'border-border-input' }}"
                               @if ($errors->has($key)) aria-invalid="true" aria-describedby="cn-{{ $part }}-err" @endif>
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

                <fieldset>
                    <legend class="{{ $lab }}">{{ __('admin.int.cn.f_buttons') }}</legend>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['options', 'reject', 'accept'] as $part)
                            @php($key = 'text.'.$tab.'.'.$part)
                            <div class="min-w-0">
                                <label for="cn-{{ $part }}" class="sr-only">{{ __('admin.int.cn.f_'.$part) }}</label>
                                <input id="cn-{{ $part }}" type="text" wire:model.blur="{{ $key }}" placeholder="{{ $defaults[$part] }}" autocomplete="off"
                                       class="field w-full rounded-md border bg-surface px-3 {{ $errors->has($key) ? 'border-danger-text' : 'border-border-input' }}"
                                       @if ($errors->has($key)) aria-invalid="true" aria-describedby="cn-{{ $part }}-err" @endif>
                            </div>
                        @endforeach
                    </div>
                    @foreach (['options', 'reject', 'accept'] as $part)
                        @error('text.'.$tab.'.'.$part)
                            <x-bs-admin::field-error id="cn-{{ $part }}-err" class="mt-1">{{ $message }}</x-bs-admin::field-error>
                        @enderror
                    @endforeach
                </fieldset>
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
                <a href="{{ route('admin.settings.integrations.consent-preview', ['locale' => $tab]) }}" target="_blank" rel="noopener" class="{{ $btnOutline }}">
                    <x-bs-admin::icon name="ri-eye" class="{{ $small }}" />{{ __('admin.int.cn.preview') }}
                </a>
                @if ($multi && $tab !== $langs[0])
                    @php($aiWhy = $ai === null ? null : 'cn-ai-why')
                    <button type="button" wire:loading.remove wire:target="translate"
                            class="{{ $ai === null ? $btnOutline : $btnLocked }}"
                            @if ($ai === null) wire:click="translate" @else aria-disabled="true" aria-describedby="{{ $aiWhy }}" @endif>
                        <x-bs-admin::icon :name="$ai === 'quota' ? 'ri-lock' : 'ri-translate-2'" class="{{ $small }}" />{{ __('admin.int.cn.ai', ['lang' => $sourceName]) }}
                    </button>
                    <span wire:loading.flex wire:target="translate" class="{{ $btnLocked }}" aria-disabled="true" aria-busy="true">
                        <x-bs-admin::icon name="ri-loader-4" class="{{ $small }}" />{{ __('admin.int.cn.ai_busy') }}
                    </span>
                @endif
                {{-- one button in both states (focus kept across the redraw): locked, it points at the one line that
                     says why (board 5b). A click first sends the field just typed in (wire:model.blur), then asks
                     only if there is something to publish; the number is read when asked. --}}
                <button type="button" wire:key="cn-publish" class="{{ $dirty === [] ? $btnLocked : $btnPrimary }}"
                        @if ($dirty === []) aria-disabled="true" aria-describedby="cn-publish-why" @endif
                        data-cn-confirm="{{ __('admin.int.cn.confirm_ok', ['n' => $next]) }}"
                        wire:loading.attr="aria-busy" wire:target="publish"
                        x-on:click="$wire.$commit().then(() => $el.getAttribute('aria-disabled') !== 'true' && $bsConfirm({ title: @js(__('admin.int.cn.confirm_title')), text: @js(__('admin.int.cn.confirm_text')), confirm: $el.dataset.cnConfirm, cancel: @js(__('admin.cancel')), danger: false, icon: 'publish' })).then(ok => ok && $wire.publish())">
                    <x-bs-admin::icon name="ri-send-plane" class="{{ $small }}" />{{ __('admin.int.cn.publish') }}
                </button>
            </div>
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
                            default => __('admin.int.cn.ai_out'),
                        } }}</span>
                    </p>
                @elseif ($aiNote !== '')
                    <p class="{{ $why }}" role="alert" wire:loading.remove wire:target="translate">
                        <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ $aiNote }}</span>
                    </p>
                @endif
            @endif
        </div>

        <div class="min-w-0">
            <div class="flex items-start gap-2 rounded-md bg-info-soft px-3 py-2.5 text-caption leading-normal text-text">
                <x-bs-admin::icon name="ri-information" class="{{ $small }} mt-0.5" /><span>{{ __('admin.int.cn.note') }}</span>
            </div>

            <h3 class="{{ $lab }}">{{ __('admin.int.cn.versions') }}</h3>
            <div class="{{ $ver }}">
                @forelse ($versions as $i => $v)
                    <div class="{{ $verRow }}" wire:key="cn-ver-{{ $v['version'] }}">
                        <span>{{ $v['author'] !== ''
                            ? __('admin.int.cn.ver_row', ['n' => $v['version'], 'when' => $v['when'], 'author' => $v['author']])
                            : __('admin.int.cn.ver_row_anon', ['n' => $v['version'], 'when' => $v['when']]) }}</span>
                        @if ($i === 0)
                            <span class="{{ $pill }}">{{ __('admin.int.cn.ver_in_use') }}</span>
                        @else
                            <span class="shrink-0 self-start whitespace-nowrap text-text-muted">{{ __('admin.int.cn.ver_replaced') }}</span>
                        @endif
                    </div>
                @empty
                    <div class="{{ $verRow }}">
                        <span>{{ __('admin.int.cn.ver_default') }}</span><span class="{{ $pill }}">{{ __('admin.int.cn.ver_in_use') }}</span>
                    </div>
                @endforelse
                @if ($versions !== [] && $older === 0)
                    <div class="{{ $verRow }}">
                        <span>{{ __('admin.int.cn.ver_platform') }}</span><span class="shrink-0 self-start whitespace-nowrap text-text-muted">{{ __('admin.int.cn.ver_replaced') }}</span>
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
                    <div class="{{ $alertErr }} items-center" role="alert">
                        <x-bs-admin::icon name="ri-error-warning" class="{{ $small }}" />
                        <span class="flex-1">{{ __('admin.int.cn.shares_error') }}</span>
                        <button type="button" class="{{ $btnOutline }} shrink-0" wire:click="loadShares"><x-bs-admin::icon name="ri-refresh" class="{{ $small }}" />{{ __('admin.int.cn.reload') }}</button>
                    </div>
                @elseif ($shares === null)
                    <div class="{{ $ver }}" aria-busy="true" aria-label="{{ __('admin.int.cn.shares_loading') }}">
                        @foreach ([40, 46, 58] as $w)
                            <div class="{{ $verRow }}"><span class="block h-3 rounded bg-surface-muted" style="width: {{ $w }}%"></span><span class="block h-3 w-[12%] rounded bg-surface-muted"></span></div>
                        @endforeach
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
