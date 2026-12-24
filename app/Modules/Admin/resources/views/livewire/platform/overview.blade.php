{{--
    "Tổng quan" of the console — design board «Nền tảng · Tổng quan», on the admin tokens. Overview.php decides
    which parts this member sees and reads each on its own: a part that could not be read leaves its place to
    the board's error card, the others stay. The container (@container/ov) sets the columns, as the board's does.
--}}
@php
    use App\Modules\Admin\Support\Customers\PlanChangePreview;
    use App\Modules\Admin\Support\Overview\PlatformOverview;
    use App\Modules\Admin\Support\Plans\PlanFeatureText;
    use App\Modules\Admin\Support\Sites\SiteFeatureRows;
    use App\Modules\Tenancy\Domains\DomainHealth;
    use Illuminate\Support\Number;

    $num = fn (int $n): string => (string) Number::format($n, locale: app()->getLocale());
    // a dot stays with the words before it (no-break space), so a wrapped line never starts with one
    $line = fn (array $parts): string => implode("\u{00A0}· ", array_filter($parts, fn (string $p): bool => $p !== ''));

    $stats = [];
    $c = $customers['data'] ?? null;
    if ($c !== null) {
        $stats['customers'] = ['label' => __('admin.overview.customers'), 'icon' => 'ri-building-2', 'n' => $c['all'],
            'parts' => [['bg-success', __('admin.overview.active', ['n' => $num($c['active'])])], ['bg-warning', __('admin.overview.suspended', ['n' => $num($c['suspended'])])]],
            'go' => __('admin.overview.see_customers'), 'url' => route('platform.tenants.index')];
    }
    $w = $websites['data'] ?? null;
    if ($w !== null && $canSites) {
        $stats['sites'] = ['label' => __('admin.overview.sites'), 'icon' => 'ri-window', 'n' => $w['all'],
            'parts' => [
                ['bg-success', __('admin.overview.active', ['n' => $num($w['active'])])], ['bg-info', __('admin.overview.provisioning', ['n' => $num($w['provisioning'])])],
                ['bg-warning', __('admin.overview.suspended', ['n' => $num($w['suspended'])])],
                // named only while there are some, so that the parts always add up to the number above
                ...($w['paused'] > 0 ? [['bg-info', __('admin.overview.paused', ['n' => $num($w['paused'])])]] : []),
                ['bg-text-faint', __('admin.overview.archived', ['n' => $num($w['archived'])])],
            ],
            'go' => __('admin.overview.see_sites'), 'url' => route('platform.sites.index')];
    }
    if ($w !== null) {
        $stats['new'] = ['label' => __('admin.overview.new'), 'icon' => 'ri-add-box', 'n' => $w['new'],
            'parts' => [['bg-info', __('admin.overview.new_window', ['from' => $newSince->format('d/m'), 'to' => $newSince->addDays(PlatformOverview::NEW_DAYS - 1)->format('d/m/Y')])]],
            'go' => null, 'url' => null];
    }
    // the figure cards a failed read left out: their places show while «Thử lại» reads again
    $missing = array_filter([
        'customers' => $customers !== null && ! $customers['ok'] ? ['ri-building-2', __('admin.overview.customers')] : null,
        'sites' => $websites !== null && ! $websites['ok'] && $canSites ? ['ri-window', __('admin.overview.sites')] : null,
        'new' => $websites !== null && ! $websites['ok'] ? ['ri-add-box', __('admin.overview.new')] : null,
    ]);

    // a group that lists fewer websites than it has says which ones it lists
    $more = fn (string $key, array $rows, int $n): string => $n > count($rows) ? __('admin.overview.more_'.$key, ['shown' => $num(count($rows)), 'n' => $num($n)]) : '';

    // «Cần chú ý»: the domain names of the websites this member may open, the websites near a limit for who may
    // open the websites or the customers, and the system email for all of the staff
    $groupLook = ['wait' => ['ri-time', 'warning'], 'broken' => ['ri-error-warning', 'danger'], 'stopped' => ['ri-close-circle', 'danger']];
    $groups = [];
    foreach ($domains['data'] ?? [] as $state => $found) {
        [$icon, $tone] = $groupLook[$state];
        $rows = [];
        foreach ($found['rows'] as $row) {
            $days = max(0, intdiv(now()->getTimestamp() - $row['since'], 86400));
            $left = max(0, DomainHealth::LOST_AFTER_DAYS - $days);
            $rows[] = ['key' => $state.'-'.$row['ulid'], 'name' => $row['site'], 'sub' => $line([$row['host'], $row['customer'], match ($state) {
                'wait' => trans_choice('admin.overview.wait_for', $days, ['n' => $num($days)]),
                'broken' => trans_choice('admin.overview.broken_for', $days, ['n' => $num($days)]).' — '.trans_choice('admin.overview.broken_left', $left, ['n' => $num($left)]),
                default => __('admin.overview.stopped_why'),
            }]), 'go' => __('admin.overview.open_domains'), 'url' => route('platform.sites.show', ['ulid' => $row['ulid'], 'tab' => 'ten-mien'])];
        }
        $groups[] = ['key' => $state, 'label' => __('admin.overview.g_'.$state), 'icon' => $icon, 'tone' => $tone, 'n' => $found['n'], 'rows' => $rows, 'meta' => $more($state, $rows, $found['n'])];
    }
    // the websites near a limit are always listed, with the time of measuring once there is one
    $measuredAt = $near['data']['measured_at'] ?? null;
    if (($near['data']['rows'] ?? []) !== []) {
        $meta = implode(' ', array_filter([$measuredAt === null ? '' : __('admin.overview.measured_at', ['time' => $measuredAt->format('H:i, d/m/Y')]), $more('near', $near['data']['rows'], $near['data']['n'])]));
        $groups[] = ['key' => 'near', 'label' => __('admin.overview.g_near'), 'icon' => 'ri-dashboard-3', 'tone' => 'warning', 'n' => $near['data']['n'], 'meta' => $meta, 'rows' => array_map(function (array $row) use ($canSites, $line): array {
            $limit = __('admin.overview.near_limit', ['name' => PlanFeatureText::name($row['feature']),
                'used' => SiteFeatureRows::usedText(['key' => $row['feature'], 'used' => $row['used']]), 'limit' => PlanChangePreview::format($row['feature'], $row['limit'])]);

            return ['key' => 'near-'.$row['ulid'], 'name' => $row['site']] + ($canSites
                ? ['sub' => $line([$row['host'], $row['customer'], $limit]), 'go' => __('admin.overview.open_features'), 'url' => route('platform.sites.show', ['ulid' => $row['ulid'], 'tab' => 'tinh-nang'])]
                : ['sub' => $line([$row['customer'], $limit]), 'go' => __('admin.overview.open_customer'), 'url' => route('platform.tenants.show', ['ulid' => $row['customer_ulid']])]);
        }, $near['data']['rows'])];
    }
    if (($mail['data']['ready'] ?? null) === false) {
        $groups[] = ['key' => 'mail', 'label' => __('admin.overview.g_mail'), 'icon' => 'ri-mail-close', 'tone' => 'danger', 'n' => 1, 'rows' => [
            ['key' => 'mail', 'name' => __('admin.overview.mail_name'), 'sub' => __('admin.overview.mail_sub'), 'go' => __('admin.overview.open_mail'),
                'url' => $canMail ? route('platform.settings.email') : null, 'lock' => __('admin.overview.mail_locked')],
        ]];
    }
    $tasks = array_sum(array_column($groups, 'n'));
    // never measured: said to who may open the websites, beside what else there is to do, and counted as none of it
    $unmeasured = ($near['ok'] ?? false) && $measuredAt === null && $near['data']['rows'] === [];
    if ($unmeasured && $canSites && $tasks > 0) {
        $groups[] = ['key' => 'near-never', 'label' => __('admin.overview.g_near'), 'icon' => 'ri-dashboard-3', 'tone' => 'info', 'count' => __('admin.overview.near_never_n'), 'rows' => [
            ['key' => 'near-never', 'name' => __('admin.overview.near_never'), 'sub' => __('admin.overview.near_never_sub'), 'url' => null, 'lock' => null],
        ]];
    }
    // the count and «nothing to do» only for who sees every part, once every one was read: the others get what there is
    $attention = ! $empty && $domains !== null;
    $attentionRead = $attention && $domains['ok'] && ($near['ok'] ?? false) && ($mail['ok'] ?? false);
    $attentionShown = $attentionRead || $groups !== [];

    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong';
    $chip = 'inline-flex min-h-[1.375rem] items-center gap-1 rounded-full px-2 text-caption font-semibold leading-snug';
    $tones = ['warning' => 'bg-warning-soft text-warning-text', 'danger' => 'bg-danger-soft text-danger-text', 'success' => 'bg-success-soft text-success-text', 'info' => 'bg-info-soft text-info-text'];
    $statLabel = 'flex items-center gap-2 font-semibold text-text-muted';
    $statGrid = 'grid grid-cols-1 gap-4 @min-[40rem]/ov:grid-cols-2 @min-[62.5rem]/ov:grid-cols-3';
    $bar = 'block animate-pulse rounded bg-surface-hover';
@endphp
<div class="@container/ov mx-auto flex w-full max-w-[90rem] flex-col gap-4 text-body"
     x-data x-on:overview-focus.window="$nextTick(() => document.getElementById('ov-h1')?.focus())">
    <x-bs-admin::screen-head :title="__('admin.dashboard')" title-id="ov-h1" :desc="__('admin.overview.desc')"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('overview', __('admin.dashboard'))" />

    @if ($failed)
        {{-- While it reads again the card is only hidden from sight, so the focus stays on «Thử lại». --}}
        <div wire:loading.class="sr-only" wire:target="retry" class="{{ $card }}">
            <div role="alert" data-ov-error class="flex flex-col items-start gap-3 px-4 py-5">
                <h2 class="{{ $h2 }}">{{ __('admin.overview.error_title') }}</h2>
                <p class="m-0 max-w-[62ch]">{{ __('admin.overview.error_body') }}</p>
                <x-bs-admin::button color="primary" wire:click="retry" wire:loading.attr="aria-disabled" wire:target="retry"><x-bs-admin::icon name="ri-refresh" class="size-ic" /><span>{{ __('admin.list.retry') }}</span></x-bs-admin::button>
            </div>
        </div>
        <div wire:loading wire:target="retry" class="w-full" aria-busy="true">
            <x-bs-admin::sr-live>{{ __('admin.overview.loading') }}</x-bs-admin::sr-live>
            <div class="flex flex-col gap-4">
                @if ($missing !== [])
                    <div class="{{ $statGrid }}">
                        @foreach ($missing as [$icon, $label])
                            <div class="{{ $card }} flex flex-col gap-2 p-4">
                                <div class="{{ $statLabel }}"><x-bs-admin::icon :name="$icon" class="size-5 shrink-0 text-primary-text" />{{ $label }}</div>
                                <span aria-hidden="true" class="{{ $bar }} h-[1.875rem] w-2/5"></span>
                                <span aria-hidden="true" class="{{ $bar }} h-3.5 w-4/5"></span>
                            </div>
                        @endforeach
                    </div>
                @endif
                @if ($attention && ! $attentionShown)
                    <div class="{{ $card }}">
                        <div class="border-b border-border px-4 py-3 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong">{{ __('admin.overview.attention') }}</div>
                        <div aria-hidden="true" class="flex flex-col gap-3 p-4"><span class="{{ $bar }} h-3.5 w-[70%]"></span><span class="{{ $bar }} h-3.5 w-[55%]"></span><span class="{{ $bar }} h-3.5 w-[62%]"></span></div>
                    </div>
                @endif
            </div>
        </div>
    @endif

    @if ($empty)
        <div class="{{ $card }} flex flex-col items-start gap-3 px-4 py-5">
            <h2 class="{{ $h2 }}">{{ __('admin.overview.empty_title') }}</h2>
            <p class="m-0 max-w-[62ch]">{{ __('admin.overview.empty_body') }}</p>
            @if ($canSites)
                <x-bs-admin::button variant="outline" color="neutral" :href="route('platform.sites.index')"><x-bs-admin::icon name="ri-window" class="size-ic" /><span>{{ __('admin.overview.empty_open') }}</span></x-bs-admin::button>
            @endif
        </div>
    @elseif ($stats !== [])
        <div class="{{ $statGrid }}">
            @foreach ($stats as $key => $s)
                <section wire:key="ov-stat-{{ $key }}" data-ov-stat="{{ $key }}" data-guide="ov-figure" aria-label="{{ $s['label'] }}" class="{{ $card }} flex flex-col gap-2 p-4">
                    <div class="{{ $statLabel }}"><x-bs-admin::icon :name="$s['icon']" class="size-5 shrink-0 text-primary-text" />{{ $s['label'] }}</div>
                    <div class="min-h-[2.125rem] text-[calc(1.75rem+var(--user-text-boost))] font-bold leading-tight text-text-strong" data-ov-n>{{ $num($s['n']) }}</div>
                    <ul role="list" class="m-0 flex list-none flex-wrap gap-x-3 gap-y-1 p-0 text-small text-text">
                        @foreach ($s['parts'] as [$dot, $words])
                            <li class="inline-flex min-w-0 items-center gap-1 [overflow-wrap:anywhere]"><span aria-hidden="true" class="size-2 shrink-0 rounded-full {{ $dot }}"></span>{{ $words }}</li>
                        @endforeach
                    </ul>
                    @if ($s['url'] !== null)
                        <a href="{{ $s['url'] }}" wire:navigate class="hit-area inline-flex min-h-control items-center gap-1 self-start rounded px-1 font-semibold text-primary-text hover:underline any-pointer-coarse:min-h-hit">{{ $s['go'] }}<x-bs-admin::icon name="ri-arrow-right-s" class="size-ic shrink-0" /></a>
                    @endif
                </section>
            @endforeach
        </div>
    @endif

    @if ($attentionShown)
        <section class="{{ $card }}" aria-labelledby="ov-attention">
            <div class="flex flex-wrap items-center gap-2 border-b border-border px-4 py-3">
                <h2 id="ov-attention" data-guide="ov-attention" class="{{ $h2 }} flex-auto">{{ __('admin.overview.attention') }}</h2>
                @if ($attentionRead)
                    <span class="{{ $chip }} {{ $tones[$tasks > 0 ? 'warning' : 'success'] }}" data-ov-tasks>{{ trans_choice('admin.overview.tasks', $tasks, ['n' => $num($tasks)]) }}</span>
                @endif
            </div>
            @if ($tasks === 0)
                <div class="flex items-center gap-2 p-4 text-success-text"><x-bs-admin::icon name="ri-checkbox-circle" class="size-ic shrink-0" /><span>{{ __($unmeasured ? 'admin.overview.all_ok_unmeasured' : 'admin.overview.all_ok') }}</span></div>
            @endif
            @foreach ($groups as $g)
                <div wire:key="ov-group-{{ $g['key'] }}" data-ov-group="{{ $g['key'] }}">
                    <div class="flex items-center gap-1.5 px-4 pb-1 pt-3">
                        <h3 id="ov-g-{{ $g['key'] }}" class="{{ $chip }} m-0 {{ $tones[$g['tone']] }}"><x-bs-admin::icon :name="$g['icon']" class="size-ic shrink-0" />{{ $g['label'] }}</h3>
                        <span class="text-small text-text-muted">{{ $g['count'] ?? trans_choice('admin.overview.items', $g['n'], ['n' => $num($g['n'])]) }}</span>
                    </div>
                    @if (($g['meta'] ?? '') !== '')
                        <p data-ov-meta class="m-0 px-4 pb-2 text-small text-text-muted [overflow-wrap:anywhere]">{{ $g['meta'] }}</p>
                    @endif
                    <ul role="list" aria-labelledby="ov-g-{{ $g['key'] }}" class="m-0 list-none p-0">
                        @foreach ($g['rows'] as $row)
                            <li wire:key="ov-row-{{ $row['key'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-border px-4 py-2.5 last:border-b-0">
                                <div class="min-w-0 flex-[1_1_16.25rem]">
                                    <div class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $row['name'] }}</div>
                                    <div class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $row['sub'] }}</div>
                                </div>
                                @if ($row['url'] !== null)
                                    <x-bs-admin::button variant="outline" color="neutral" size="sm" :href="$row['url']" class="@max-[29.9375rem]/ov:w-full" aria-label="{{ $row['go'] }}: {{ $row['name'] }}">{{ $row['go'] }}</x-bs-admin::button>
                                @elseif ($row['lock'] !== null)
                                    <p class="m-0 flex items-start gap-1.5 text-small text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-ic shrink-0" /><span>{{ $row['lock'] }}</span></p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </section>
    @endif
</div>
