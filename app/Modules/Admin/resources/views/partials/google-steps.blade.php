{{--
    «Đưa website lên Google» (boards 02 and 01, the shared `ggView`): the same card on «Tổng quan»
    and at the top of «Google & mạng xã hội». $gg is GoogleSteps::read() (null = it could not be
    read); the host's actions are ManagesGoogleSteps. While «Thử lại» runs the card shows its
    skeleton («Đang tải»). Put away («Ẩn danh sách này»), the card is gone; $ggRestoreHere draws
    «Hiện lại “Đưa website lên Google”» in its place (settings), the dashboard puts that link in
    «Cần giúp?».

    @param  array|null  $gg
    @param  string  $ggId           the heading's id
    @param  string  $ggHidMsg       the words of the "hidden from Google" state
    @param  string|null  $ggSeoUrl  the button of that state (null = none)
    @param  string|null  $ggSitemapUrl  «Bật sitemap»: the settings page at its sitemap switch; null on
                         that page itself, where the button asks the page to show the switch
    @param  string|null  $ggDomainUrl  «Gắn tên miền» (null when the member cannot open the domains)
    @param  bool  $ggRestoreHere
--}}
@php
    use App\Modules\Admin\Livewire\Concerns\ManagesGoogleSteps;
    use App\Modules\Admin\Support\GoogleSteps;
    use App\Modules\Tenancy\Domains\DomainName;
    use Illuminate\Support\Js;

    $ggCard = 'min-w-0 rounded-md border border-border bg-surface shadow-card @container';
    $ggCh = 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3';
    $ggH2 = 'text-[calc(1rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong';
    $ggGhost = 'hit-area inline-flex min-h-control max-w-full shrink-0 items-center justify-center gap-1.5 rounded px-3.5 py-1.5 text-body font-medium leading-tight text-primary-text transition-colors hover:bg-primary/10';
    $ggChip = 'inline-flex min-h-6 max-w-full items-center gap-1 rounded-full px-2 py-0.5 text-caption font-semibold leading-[1.4] [overflow-wrap:anywhere]';
    $ggDoneTint = 'bg-[color-mix(in_srgb,var(--color-success-base)_12%,var(--color-surface))] text-success-text';
    $ggSub = 'text-small leading-normal text-text-muted [overflow-wrap:anywhere]';
    $ggIc = 'size-[calc(1.125rem+var(--user-text-boost))]';
    $ggCall = fn (bool $ok): string => '$wire.sitemapCopied('.($ok ? 'true' : 'false').')';

    $ggOk = $gg !== null;
    $ggAway = $ggOk && $gg['put_away'];
    $ggDone = $ggOk ? $gg['done'] : [];
    $ggDom = $ggOk ? (string) $gg['domain'] : '';
    $ggList = $ggOk && $gg['state'] === 'list';
    $ggMsg = match (true) {
        ! $ggOk => ['danger', 'ri-error-warning', __('admin.gsteps.err_title'), __('admin.gsteps.err_text'), __('admin.gsteps.retry'), null, 'retryGoogleSteps'],
        $gg['state'] === 'nodom' => ['info', 'ri-global', __('admin.gsteps.nodom_title'), __('admin.gsteps.nodom_text'), $ggDomainUrl !== null ? __('admin.gsteps.nodom_btn') : '', $ggDomainUrl, null],
        $gg['state'] === 'hidden' => ['warning', 'ri-eye-off', __('admin.gsteps.hidden_title'), $ggHidMsg, $ggSeoUrl !== null ? __('admin.gsteps.hidden_btn') : '', $ggSeoUrl, null],
        default => null,
    };

    // The tasks: [key, icon, title, text, the address line, the main button (link or copy), the external link, markable].
    $ggRows = [];
    if ($ggList) {
        $integ = route('admin.settings.integrations');
        // With «Tạo sitemap.xml tự động» off the address answers nothing: no address, nothing to copy,
        // open or mark, only the way to the switch.
        $sitemap = $gg['sitemap'] ? ManagesGoogleSteps::sitemapUrl($ggDom) : null;
        $ggRows = [
            ['k' => 'v', 'icon' => 'ri-shield-check', 'title' => __('admin.gsteps.v_title'), 'sub' => __('admin.gsteps.v_text'), 'url' => null,
                'b1' => ['href' => $integ.'#google-search-console', 'label' => __($ggDone['v'] ? 'admin.gsteps.view_code' : 'admin.gsteps.v_enter'), 'aria' => __($ggDone['v'] ? 'admin.gsteps.v_view_aria' : 'admin.gsteps.v_enter_aria'), 'icon' => 'ri-arrow-right'],
                'lk' => null, 'mk' => false],
            $sitemap !== null
                ? ['k' => 's', 'icon' => 'ri-node-tree', 'title' => __('admin.gsteps.s_title'), 'sub' => __('admin.gsteps.s_text'), 'url' => $sitemap,
                    'b1' => ['copy' => $sitemap, 'label' => __('admin.copy'), 'aria' => __('admin.gsteps.copy_aria'), 'icon' => 'ri-file-copy'],
                    'lk' => ['href' => GoogleSteps::searchConsoleUrl($ggDom, $ggDone['v']), 'label' => __('admin.gsteps.s_open'), 'aria' => __('admin.gsteps.s_open_aria')], 'mk' => true]
                : ['k' => 's', 'icon' => 'ri-node-tree', 'title' => __('admin.gsteps.s_title'), 'sub' => __('admin.gsteps.s_off_text'), 'url' => null, 'wait' => true,
                    'b1' => ['href' => $ggSitemapUrl, 'label' => __('admin.gsteps.s_off_btn'), 'aria' => __('admin.gsteps.s_off_btn_aria'), 'icon' => 'ri-arrow-right'],
                    'lk' => null, 'mk' => false],
            ['k' => 'g', 'icon' => 'ri-search-eye', 'title' => __('admin.gsteps.g_title'), 'sub' => __('admin.gsteps.g_text'), 'url' => null, 'b1' => null,
                'lk' => ['href' => 'https://www.google.com/search?q=site:'.rawurlencode($ggDom), 'label' => __('admin.gsteps.g_open'), 'aria' => __('admin.gsteps.g_open_aria', ['domain' => DomainName::display($ggDom)])], 'mk' => true],
            ['k' => 'b', 'icon' => 'ri-search', 'title' => __('admin.gsteps.b_title'), 'sub' => __('admin.gsteps.b_text'), 'url' => null,
                'b1' => ['href' => $integ.'#bing-webmaster', 'label' => __($ggDone['b'] ? 'admin.gsteps.view_code' : 'admin.gsteps.b_enter'), 'aria' => __($ggDone['b'] ? 'admin.gsteps.b_view_aria' : 'admin.gsteps.b_enter_aria'), 'icon' => 'ri-arrow-right'],
                'lk' => null, 'mk' => false],
        ];
        // The website moved to another domain of its own: Google is told first. The steps go once it is done.
        if ($gg['old'] !== null) {
            [$ggOld, $ggNew] = [DomainName::display($gg['old']), DomainName::display($ggDom)];
            array_unshift($ggRows, ['k' => 'm', 'icon' => 'ri-arrow-left-right', 'title' => __('admin.gsteps.m_title'), 'sub' => __('admin.gsteps.m_text'), 'url' => $ggOld.' → '.$ggNew,
                'steps' => $ggDone['m'] ? [] : [__('admin.gsteps.m_step1', ['old' => $ggOld]), __('admin.gsteps.m_step2'), __('admin.gsteps.m_step3', ['new' => $ggNew])],
                'b1' => null, 'lk' => ['href' => 'https://search.google.com/search-console', 'label' => __('admin.gsteps.s_open'), 'aria' => __('admin.gsteps.s_open_aria')], 'mk' => true]);
        }
    }
@endphp
@if ($ggAway)
    @if ($ggRestoreHere)
        <button type="button" id="{{ $ggId }}-show" wire:click="showGoogleSteps" wire:loading.attr="disabled" wire:target="showGoogleSteps" class="{{ $ggGhost }} self-start" data-google-steps-restore>
            <x-bs-admin::icon name="ri-eye" class="size-ic" /><span>{{ __('admin.gsteps.show') }}</span>
        </button>
    @endif
@else
    <section class="{{ $ggCard }}" aria-labelledby="{{ $ggId }}" wire:loading.attr="aria-busy" wire:target="retryGoogleSteps" data-google-steps>
        <div class="{{ $ggCh }}">
            <h2 id="{{ $ggId }}" tabindex="-1" class="{{ $ggH2 }}">{{ __('admin.gsteps.title') }}</h2>
            @if ($ggOk && $gg['all'])
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <button type="button" wire:click="hideGoogleSteps" wire:loading.attr="disabled" wire:target="hideGoogleSteps" class="{{ $ggGhost }}">
                        <x-bs-admin::icon name="ri-eye-off" class="size-ic" /><span>{{ __('admin.gsteps.hide') }}</span>
                    </button>
                </div>
            @endif
        </div>
        <div class="flex flex-col gap-2 p-4">
            {{-- «Đang tải»: while «Thử lại» reads the list again. --}}
            <div wire:loading.flex wire:target="retryGoogleSteps" role="status" class="flex-col gap-2">
                <x-bs-admin::skeleton class="h-5 w-3/5" />
                <x-bs-admin::skeleton class="h-[4.125rem]" />
                <x-bs-admin::skeleton class="h-[4.125rem]" />
                <x-bs-admin::skeleton class="h-[4.125rem]" />
                <span class="sr-only">{{ __('admin.gsteps.loading') }}</span>
            </div>
            <div wire:loading.remove wire:target="retryGoogleSteps" class="flex flex-col gap-2">
                @if ($ggMsg !== null)
                    <x-bs-admin::alert :color="$ggMsg[0]" :icon="$ggMsg[1]" role="status">
                        <div class="flex min-w-0 flex-col items-start gap-2">
                            <div><strong>{{ $ggMsg[2] }}</strong> {{ $ggMsg[3] }}</div>
                            @if ($ggMsg[6] !== null)
                                <x-bs-admin::button variant="outline" color="neutral" wire:click="{{ $ggMsg[6] }}" class="max-w-full shrink-0"><span>{{ $ggMsg[4] }}</span></x-bs-admin::button>
                            @elseif ($ggMsg[4] !== '')
                                <x-bs-admin::button variant="outline" color="neutral" :href="$ggMsg[5]" class="max-w-full shrink-0"><span>{{ $ggMsg[4] }}</span></x-bs-admin::button>
                            @endif
                        </div>
                    </x-bs-admin::alert>
                @endif
                @if ($ggList)
                    <div class="mb-1 {{ $ggSub }}"><strong class="text-text-strong">{{ $gg['all'] ? __('admin.gsteps.prog_all', ['t' => $gg['t']]) : __('admin.gsteps.prog', ['n' => $gg['n'], 't' => $gg['t']]) }}</strong> {{ $gg['all'] ? __('admin.gsteps.intro_all') : __('admin.gsteps.intro') }}</div>
                    <div role="list" class="flex flex-col gap-2">
                        @foreach ($ggRows as $w)
                            @php
                                $d = $ggDone[$w['k']];
                                $wait = $w['wait'] ?? false;
                            @endphp
                            <div role="listitem" wire:key="gg-{{ $w['k'] }}" data-google-step="{{ $w['k'] }}" data-done="{{ $d ? 'true' : 'false' }}"
                                 class="relative grid grid-cols-[2.25rem_minmax(0,1fr)] items-start gap-x-3 gap-y-2.5 overflow-hidden rounded-md border border-border px-3.5 pt-3.5 pb-4 @min-[40.0625rem]:grid-cols-[2.25rem_minmax(0,1fr)_auto] @min-[40.0625rem]:items-center">
                                <span @class(['flex size-9 items-center justify-center rounded-full',
                                    $ggDoneTint => $d,
                                    'bg-surface-hover text-text' => ! $d])>
                                    <x-bs-admin::icon :name="$d ? 'ri-check' : $w['icon']" :class="$ggIc" />
                                </span>
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 text-body leading-[1.45] font-semibold text-text-strong">
                                        <span>{{ $w['title'] }}</span>
                                        <span @class([$ggChip, $ggDoneTint => $d, 'bg-warning-soft text-warning-text' => $wait, 'bg-surface-hover text-text' => ! $d && ! $wait])>
                                            <x-bs-admin::icon :name="$d ? 'ri-checkbox-circle' : ($wait ? 'ri-pause-circle' : 'ri-checkbox-blank-circle')" class="size-[calc(0.8125rem+var(--user-text-boost))] shrink-0" />{{ __($d ? 'admin.gsteps.chip_done' : ($wait ? 'admin.gsteps.chip_wait_sitemap' : ($w['k'] === 'b' ? 'admin.gsteps.chip_optional' : 'admin.gsteps.chip_todo'))) }}
                                        </span>
                                    </div>
                                    <p class="mt-0.5 {{ $ggSub }}">{{ $w['sub'] }}</p>
                                    @if ($w['url'] !== null)
                                        <p class="mt-0.5 font-mono text-small leading-normal text-text-strong [overflow-wrap:anywhere]">{{ $w['url'] }}</p>
                                    @endif
                                    @if (($w['steps'] ?? []) !== [])
                                        <ol class="mt-1 flex list-decimal flex-col gap-0.5 pl-5 {{ $ggSub }}">
                                            @foreach ($w['steps'] as $step)
                                                <li>{{ $step }}</li>
                                            @endforeach
                                        </ol>
                                        <p class="mt-0.5 {{ $ggSub }}">{{ __('admin.gsteps.m_note') }}</p>
                                    @endif
                                </div>
                                <div class="col-start-2 flex flex-wrap gap-2 @min-[40.0625rem]:col-start-auto">
                                    @if ($w['b1'] !== null && isset($w['b1']['copy']))
                                        <x-bs-admin::button variant="outline" color="neutral" class="max-w-full shrink-0" :aria-label="$w['b1']['aria']"
                                            x-data x-on:click="navigator.clipboard ? navigator.clipboard.writeText({{ Js::from($w['b1']['copy']) }}).then(() => {{ $ggCall(true) }}, () => {{ $ggCall(false) }}) : {{ $ggCall(false) }}">
                                            <x-bs-admin::icon :name="$w['b1']['icon']" class="size-ic" /><span>{{ $w['b1']['label'] }}</span>
                                        </x-bs-admin::button>
                                    @elseif ($w['b1'] !== null && $w['b1']['href'] === null)
                                        <x-bs-admin::button variant="outline" color="neutral" class="max-w-full shrink-0" :aria-label="$w['b1']['aria']" x-data x-on:click="$dispatch('seo-show-sitemap')">
                                            <x-bs-admin::icon :name="$w['b1']['icon']" class="size-ic" /><span>{{ $w['b1']['label'] }}</span>
                                        </x-bs-admin::button>
                                    @elseif ($w['b1'] !== null)
                                        <x-bs-admin::button variant="outline" color="neutral" :href="$w['b1']['href']" class="max-w-full shrink-0" :aria-label="$w['b1']['aria']">
                                            <x-bs-admin::icon :name="$w['b1']['icon']" class="size-ic" /><span>{{ $w['b1']['label'] }}</span>
                                        </x-bs-admin::button>
                                    @endif
                                    @if ($w['lk'] !== null)
                                        <x-bs-admin::button variant="outline" color="neutral" :href="$w['lk']['href']" :navigate="false" target="_blank" rel="noopener" class="max-w-full shrink-0" :aria-label="$w['lk']['aria']">
                                            <x-bs-admin::icon name="ri-external-link" class="size-ic" /><span>{{ $w['lk']['label'] }}</span>
                                        </x-bs-admin::button>
                                    @endif
                                    @if ($w['mk'])
                                        <button type="button" wire:click="markGoogleStep({{ Js::from($w['k']) }}, {{ $d ? 'false' : 'true' }}, {{ Js::from($ggDom) }})" wire:loading.attr="disabled" wire:target="markGoogleStep"
                                                class="{{ $ggGhost }}" aria-label="{{ __($d ? 'admin.gsteps.unmark_aria' : 'admin.gsteps.mark_aria', ['task' => $w['title']]) }}">
                                            <x-bs-admin::icon :name="$d ? 'ri-arrow-go-back' : 'ri-check'" class="size-ic" /><span>{{ __($d ? 'admin.gsteps.unmark' : 'admin.gsteps.mark') }}</span>
                                        </button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </section>
@endif
