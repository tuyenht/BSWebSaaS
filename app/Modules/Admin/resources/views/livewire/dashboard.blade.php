{{--
    "Tổng quan" — design board 02, ported onto the admin tokens. Every card appears only for a
    member whose permissions and the website's modules allow what it links to (Dashboard.php);
    a card whose read failed shows plain words and "Thử lại" while the others stay right.
    The card container (@container/tq) sets the columns, as the board's `tq` container does.
--}}
@php
    use App\Modules\Tenancy\Context\SiteTime;
    use Illuminate\Support\Number;

    $locale = app()->getLocale();
    $siteTime = app(SiteTime::class);
    $nowAt = $siteTime->now();
    $num = fn (int $n): string => $n > $cap ? Number::format($cap, locale: $locale).'+' : Number::format($n, locale: $locale);
    $ago = function (?\DateTimeInterface $at) use ($siteTime, $nowAt, $locale): string {
        $t = $siteTime->forDisplay($at);

        return $t === null ? '' : $t->locale($locale)->diffForHumans($nowAt);
    };
    $stamp = function (?\DateTimeInterface $at) use ($siteTime): string {
        $t = $siteTime->forDisplay($at);

        return $t === null ? '' : __('dash.at', ['date' => $t->format('d/m/Y'), 'time' => $t->format('H:i')]);
    };
    $meta = fn (array $parts): string => implode(' · ', array_values(array_filter($parts, fn ($p): bool => is_string($p) && trim($p) !== '')));
    $statusLabel = fn (array $row): string => is_string($row['stage'] ?? null) && $row['stage'] !== '' ? $row['stage'] : __('entries.status_'.$row['status']);
    $typeIcon = fn (array $row): string => ($row['type'] ?? '') === 'page' ? 'ri-file-text' : 'ri-article';

    // The board's shared pieces, on the admin tokens.
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card @container';
    $ch = 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3';
    $h2 = 'text-[calc(1rem+var(--user-text-boost))] font-semibold leading-[1.4] text-text-strong';
    $ghost = 'hit-area inline-flex min-h-control max-w-full shrink-0 items-center justify-center gap-1.5 rounded px-3.5 py-1.5 text-body font-medium leading-tight text-primary-text transition-colors hover:bg-primary/10';
    $chip = 'inline-flex min-h-[1.375rem] items-center gap-1 rounded-full px-2 text-caption font-semibold leading-snug';
    $tones = [
        'info' => 'bg-info-soft text-info-text',
        'warn' => 'bg-warning-soft text-warning-text',
        'danger' => 'bg-danger-soft text-danger-text',
        'ok' => 'bg-success-soft text-success-text',
        '' => 'bg-primary-soft text-primary-text',
    ];
    $tic = 'inline-flex size-9 shrink-0 items-center justify-center rounded-full';
    $tt = 'font-semibold leading-[1.45] text-text-strong [overflow-wrap:break-word]';
    $ts = 'text-small leading-normal text-text-muted [overflow-wrap:anywhere]';
    $li = 'grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2.5 border-t border-border px-4 py-2.5 first:border-t-0 @max-[27.4375rem]:grid-cols-[auto_minmax(0,1fr)] @max-[27.4375rem]:[&>a]:col-start-2 @max-[27.4375rem]:[&>a]:justify-self-start';
    $lm = 'flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-text-muted';
    $foot = 'flex flex-wrap gap-2 border-t border-border px-4 py-3';
    $empty = 'flex flex-col items-start gap-2 p-4 text-text-muted';

    // 1 · Việc cần làm hôm nay
    $todoItems = [];
    $leads = $todo['data']['leads'] ?? null;
    if (is_array($leads) && $leads['count'] > 0) {
        $latest = $leads['latest'];
        $todoItems[] = [
            'icon' => 'ri-mail-unread', 'tone' => 'info',
            'text' => __('dash.todo_leads', ['n' => $num($leads['count'])]),
            'sub' => $latest === null ? '' : ($latest['name'] !== ''
                ? __('dash.todo_leads_sub', ['name' => $latest['name'], 'form' => $latest['form'], 'when' => $ago($latest['at'])])
                : __('dash.todo_leads_sub_anon', ['form' => $latest['form'], 'when' => $ago($latest['at'])])),
            'btn' => __('dash.todo_leads_btn'), 'url' => route('admin.forms.index', ['status' => 'new']),
        ];
    }
    $rev = $review !== null && $review['ok'] ? $review['data'] : null;
    if ($rev !== null && $rev['queue_n'] > 0) {
        $todoItems[] = [
            'icon' => 'ri-inbox-archive', 'tone' => 'warn',
            'text' => __('dash.todo_review', ['n' => $rev['queue_more'] ? $num($cap + 1) : $num($rev['queue_n'])]),
            'sub' => $rev['oldest'] !== null && ! $rev['queue_more'] ? __('dash.todo_review_sub', ['title' => $rev['oldest']]) : '',
            'btn' => __('dash.todo_review_btn'), 'url' => route('admin.entries.review'),
        ];
    }
    $wr = $mine !== null && $mine['ok'] ? $mine['data'] : null;
    if ($wr !== null && $wr['returned'] !== []) {
        $first = $wr['returned'][0];
        $todoItems[] = [
            'icon' => 'ri-arrow-go-back', 'tone' => 'danger',
            'text' => __('dash.todo_returned', ['n' => $num(count($wr['returned']))]),
            'sub' => __('dash.todo_returned_sub', ['title' => $first['title'], 'reason' => $first['reason']]),
            'btn' => __('dash.todo_returned_btn'), 'url' => $first['url'],
        ];
    }
    foreach ($domains as $d) {
        $by = $d['by'] !== null ? $siteTime->forDisplay($d['by'])?->format('d/m/Y') : null;
        $todoItems[] = [
            'icon' => 'ri-global', 'tone' => 'danger',
            'text' => $d['state'] === 'lost' ? __('dash.todo_domain_lost', ['name' => $d['name']]) : __('dash.todo_domain', ['name' => $d['name']]),
            'sub' => match (true) {
                $d['state'] === 'lost' => __('dash.todo_domain_lost_sub', ['name' => $d['name']]),
                $by !== null && $d['state'] === 'wait' => __('dash.todo_domain_wait_by', ['date' => $by]),
                $by !== null => __('dash.todo_domain_by', ['date' => $by, 'name' => $d['name']]),
                default => '',
            },
            'btn' => __('dash.todo_domain_btn'), 'url' => route('admin.settings.domains'),
        ];
    }
    $todoFailed = ! $todo['ok'];

    // 2 · Bắt đầu: the steps not done yet; the ring counts every step.
    $steps = $start !== null && $start['ok'] ? $start['data'] : [];
    $stepsLeft = array_values(array_filter($steps, fn (array $s): bool => ! $s['done']));
    $stepsDone = count($steps) - count($stepsLeft);
    // $startShow: decided in the component, which reads «Đưa website lên Google» only when it is off.

    // Đưa website lên Google: for whoever runs the settings, once the «Bắt đầu» list is not showing
    // (a brand-new website finds «Gắn tên miền riêng» there first); put away, «Cần giúp?» brings it back.
    $ggOn = $google !== null && ! $startShow;
    $ggAway = $ggOn && $google['data'] !== null && $google['data']['put_away'];
    // With no support channel set «Cần giúp?» promises none: it stays only for its «show again» buttons.
    $helpSet = \App\Modules\Admin\Errors\SupportChannels::any($help);
    $helpCard = $helpSet || ($start !== null && $startHidden) || $ggAway;
    $ringC = 2 * M_PI * 26;
    $ringDash = $steps === [] ? 0 : $ringC * $stepsDone / count($steps);

    // 3 · Duyệt bài: the three tabs.
    $revTabs = $rev === null ? [] : [
        'queue' => ['label' => __('dash.rev_tab_queue'), 'n' => $rev['queue_more'] ? $num($cap + 1) : $num($rev['queue_n']), 'rows' => $rev['queue'], 'empty' => __('dash.rev_empty_queue')],
        'mine' => ['label' => __('dash.rev_tab_mine'), 'n' => $num($rev['mine_n']), 'rows' => $rev['mine'], 'empty' => __('dash.rev_empty_mine')],
        'sched' => ['label' => __('dash.rev_tab_sched'), 'n' => $num($rev['sched_n']), 'rows' => $rev['sched'], 'empty' => __('dash.rev_empty_sched')],
    ];
    $schedMore = $rev === null ? 0 : max(0, $rev['sched_n'] - count($rev['sched']));

    // 4 · Bài của tôi: the member's own posts, by status, in the posts list.
    $postsList = fn (array $q = []): string => route('admin.entries.index', array_merge($postsSection !== null ? ['section' => $postsSection] : [], $q));
    $tileTone = ['draft' => '', 'pending' => 'warn', 'scheduled' => 'info', 'published' => 'ok'];
    $tileIcon = ['draft' => 'ri-draft', 'pending' => 'ri-inbox-unarchive', 'scheduled' => 'ri-calendar-schedule', 'published' => 'ri-global'];

    // The guide's steps: the cards this member sees (help only with a way to reach it), so it never names a hidden one.
    $guideSteps = array_keys(array_filter([
        'todo' => $todoItems !== [] || $todoFailed, 'start' => $startShow, 'review' => $review !== null,
        'returned' => $wr !== null && $wr['returned'] !== [], 'mine' => $mine !== null, 'quick' => $quick !== [], 'help' => $helpSet,
    ]));

    // The line under the name: today's picture of the website, its name in bold.
    $headDesc = $siteName !== '' ? new \Illuminate\Support\HtmlString(__('dash.desc', ['site' => '<strong class="font-semibold text-text">'.e($siteName).'</strong>'])) : null;
@endphp
<div class="@container/tq mx-auto flex w-full max-w-[80rem] flex-col gap-4"
     x-data x-on:dash-focus.window="$nextTick(() => (document.getElementById($event.detail.id) ?? document.getElementById('tq-h1'))?.focus())">
    {{-- The shared screen head: the board draws no trail here (the first screen), the name, «Hướng dẫn» and the line about today. --}}
    <x-bs-admin::screen-head :title="__('admin.dashboard')" title-id="tq-h1"
        :desc="$headDesc"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('dashboard', __('admin.dashboard'), $guideSteps, $guideWorkflows)" />

    {{-- The member's sign-in opened the paused website again (SiteReopenedNotice): said on one visit, until «Đã hiểu». --}}
    @if ($reopened)
        <x-bs-admin::alert color="success" role="status" data-state="site-reopened" class="border border-success-base/25"><div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <x-bs-admin::icon name="ri-checkbox-circle" class="size-ic shrink-0" />
            <span class="min-w-0 flex-[1_1_15rem]"><b>{{ __('dash.reopened') }}</b> {{ __('dash.reopened_text') }}@if ($reopenedIdleDays !== null) {{ __('dash.reopened_idle', ['days' => $reopenedIdleDays]) }}@endif</span>
            <x-bs-admin::button variant="outline" color="neutral" wire:click="ackReopened" class="max-w-full shrink-0"><span>{{ __('admin.hint.ok') }}</span></x-bs-admin::button>
        </div></x-bs-admin::alert>
    @endif

    {{-- The free trial near or at a limit (Support\Dashboard\TrialRoom). Every meter the member may see, each with its own state. --}}
    @if ($room !== null)
        @php
            $roomWord = $room['full'] ? 'full' : 'near';
            // Who is offered no plan now, nor told whom to ask for one, is told only what they can do themselves.
            $roomWay = ! $roomAsk && ! ($roomOffer && $help['mailto'] !== '') ? '_own' : '';
            $roomLabels = ['entries' => __('dash.tr_entries'), 'products' => __('dash.m_prod'), 'storage' => __('dash.st_label')];
            $roomBar = ['ok' => 'bg-primary', 'warn' => 'bg-warning', 'full' => 'bg-danger'];
        @endphp
        <section class="{{ $card }}" aria-labelledby="tq-h-tr" data-state="trial-room" data-k="{{ $roomWord }}">
            <div class="{{ $ch }}">
                <h2 id="tq-h-tr" class="{{ $h2 }}">{{ __('dash.tr_title_'.$roomWord) }}</h2>
                <span class="{{ $chip }} {{ $tones[$room['full'] ? 'danger' : 'warn'] }}"><x-bs-admin::icon name="ri-error-warning" class="size-ic-sm" />{{ __('dash.tr_chip_'.$roomWord) }}</span>
            </div>
            <div class="flex min-w-0 flex-col items-start gap-3 p-4">
                <p class="m-0 text-body leading-[1.55]">{{ __('dash.tr_text_'.$roomWord.$roomWay) }}</p>
                <div class="grid w-full grid-cols-[repeat(auto-fit,minmax(min(100%,12.5rem),1fr))] gap-x-5 gap-y-3">
                    @foreach ($room['rows'] as $row)
                        @php
                            $rowValue = __('dash.tr_value', ['used' => $row['used'], 'limit' => $row['limit']]);
                            $rowSay = $row['state'] === 'full' ? __('dash.tr_row_full') : __($row['key'] === 'storage' ? 'dash.tr_left_size' : 'dash.tr_left', ['left' => $row['left']]);
                        @endphp
                        <div class="flex min-w-0 flex-col gap-1.5" data-meter="{{ $row['key'] }}" data-k="{{ $row['state'] }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5 text-body">
                                <span>{{ $roomLabels[$row['key']] }}</span><b class="font-semibold text-text-strong">{{ $rowValue }}</b>
                            </div>
                            <div class="h-2 overflow-hidden rounded bg-surface-hover ring-1 ring-inset ring-border" role="progressbar" aria-label="{{ $roomLabels[$row['key']] }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $row['pct'] }}" aria-valuetext="{{ $rowValue }}. {{ $rowSay }}">
                                <span class="block h-full rounded {{ $roomBar[$row['state']] }}" style="width: {{ $row['pct'] }}%"></span>
                            </div>
                            <div class="{{ $ts }}">{{ $rowSay }}</div>
                        </div>
                    @endforeach
                </div>
                @if ($roomAsk)
                    <p data-plan-lock-ask class="m-0 {{ $ts }}">{{ __('admin.plan_lock.ask') }}</p>
                @elseif ($roomOffer && $help['mailto'] !== '')
                    <x-bs-admin::plan-lock size="md" tone="primary" icon="ri-price-tag-3" :href="$help['mailto']" :offer="true" />
                @endif
            </div>
        </section>
    @endif

    {{-- 1 · Việc cần làm hôm nay --}}
    @if ($todoItems !== [] || $todoFailed)
        <section class="{{ $card }}" aria-labelledby="tq-h-todo" data-guide="dash-todo">
            <div class="{{ $ch }}">
                <h2 id="tq-h-todo" tabindex="-1" class="{{ $h2 }}">{{ __('dash.todo_title') }}</h2>
                @if ($todoItems !== [])
                    <span class="{{ $chip }} {{ $tones['warn'] }}"><x-bs-admin::icon name="ri-checkbox-multiple" class="size-ic-sm" />{{ __('dash.todo_count', ['n' => $num(count($todoItems))]) }}</span>
                @endif
            </div>
            @if ($todoFailed)
                @include('admin::livewire.dashboard.card-error', ['card' => 'todo', 'label' => __('dash.todo_title')])
            @endif
            <div>
                @foreach ($todoItems as $t)
                    <div class="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 border-t border-border px-4 py-3 first:border-t-0 @max-[32.4375rem]:grid-cols-[auto_minmax(0,1fr)] @max-[32.4375rem]:[&>a]:col-span-full @max-[32.4375rem]:[&>a]:w-full">
                        <span class="{{ $tic }} {{ $tones[$t['tone']] }}" aria-hidden="true"><x-bs-admin::icon :name="$t['icon']" class="size-[calc(1.0625rem+var(--user-text-boost))]" /></span>
                        <div class="flex min-w-0 flex-col gap-0.5">
                            <div class="{{ $tt }}">{{ $t['text'] }}</div>
                            @if ($t['sub'] !== '')
                                <div class="{{ $ts }}">{{ $t['sub'] }}</div>
                            @endif
                        </div>
                        <x-bs-admin::button variant="outline" color="neutral" :href="$t['url']" class="max-w-full shrink-0">
                            <span>{{ $t['btn'] }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" />
                        </x-bs-admin::button>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- 2 · Bắt đầu với website của bạn --}}
    @if ($startShow)
        <section class="{{ $card }}" aria-labelledby="tq-h-start" data-guide="dash-start">
            <div class="{{ $ch }}">
                <h2 id="tq-h-start" tabindex="-1" class="{{ $h2 }}">{{ __('dash.start_title') }}</h2>
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <button type="button" wire:click="hideStart" wire:loading.attr="disabled" wire:target="hideStart" class="{{ $ghost }}">
                        <x-bs-admin::icon name="ri-eye-off" class="size-ic" /><span>{{ __('dash.start_hide') }}</span>
                    </button>
                </div>
            </div>
            @if (! $start['ok'])
                @include('admin::livewire.dashboard.card-error', ['card' => 'start', 'label' => __('dash.start_title')])
            @else
                <div class="flex min-w-0 flex-col gap-4 p-4">
                    <div class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-4">
                        <div class="relative size-16 shrink-0" role="img" aria-label="{{ __('dash.start_aria', ['done' => $stepsDone, 'total' => count($steps)]) }}">
                            <svg width="64" height="64" viewBox="0 0 64 64" aria-hidden="true" class="block -rotate-90">
                                <circle cx="32" cy="32" r="26" fill="none" stroke-width="7" class="stroke-surface-hover"></circle>
                                <circle cx="32" cy="32" r="26" fill="none" stroke-width="7" stroke-linecap="round" class="stroke-primary" stroke-dasharray="{{ number_format($ringDash, 1, '.', '') }} {{ number_format($ringC, 1, '.', '') }}"></circle>
                            </svg>
                            <b aria-hidden="true" class="absolute inset-0 flex items-center justify-center text-body font-bold text-text-strong">{{ $stepsDone }}/{{ count($steps) }}</b>
                        </div>
                        <div class="min-w-0">
                            <div class="{{ $tt }}">{{ __('dash.start_progress', ['done' => $stepsDone, 'total' => count($steps)]) }}</div>
                            <div class="{{ $ts }}">{{ __('dash.start_hint') }}</div>
                        </div>
                    </div>
                    <div class="grid grid-cols-[repeat(auto-fill,minmax(min(100%,15.625rem),1fr))] gap-3">
                        @foreach ($stepsLeft as $s)
                            <div class="flex min-w-0 flex-col items-start gap-2 rounded-md border border-border bg-surface p-3">
                                <div class="{{ $tt }}">{{ __('dash.step_'.$s['key']) }}</div>
                                <div class="{{ $ts }}">{{ __('dash.step_'.$s['key'].'_sub') }}</div>
                                <x-bs-admin::button variant="outline" color="neutral" :href="$s['url']" class="max-w-full shrink-0">
                                    <span>{{ __('dash.step_'.$s['key'].'_btn') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" />
                                </x-bs-admin::button>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </section>
    @endif

    {{-- Đưa website lên Google (board 02, the shared ggView) --}}
    @if ($ggOn && ! $ggAway)
        @include('admin::partials.google-steps', [
            'gg' => $google['data'], 'ggId' => 'tq-h-gg', 'ggHidMsg' => __('admin.gsteps.hidden_text_dash'),
            'ggSeoUrl' => route('admin.settings.seo').'#google-indexing', 'ggSitemapUrl' => route('admin.settings.seo').'#sitemap', 'ggDomainUrl' => $google['domains'], 'ggRestoreHere' => false,
        ])
    @endif

    {{-- Thẻ số liệu (board 02's figure row): «Trang», «Bài viết», «Sản phẩm», «Khách liên hệ · 7 ngày»
         for whoever may open their lists, then «Dung lượng đã dùng» for whoever runs the website's
         settings. A card is locked while the website lacks its module; a failed read shows «Thử lại».
         The columns follow the number of cards, as the board's `tq-stats[data-n]` does. --}}
    @php
        $statCards = $stats['cards'];
        $statN = count($statCards) + ($storage !== null ? 1 : 0);
    @endphp
    @if ($statN > 0)
        @php
            $stat = 'flex h-full w-full flex-col items-start gap-1.5 rounded-md p-4 text-left';
            $statHead = 'flex w-full items-start justify-between gap-2';
            $statLab = 'min-w-0 text-small font-semibold leading-[1.4] text-text-muted [overflow-wrap:anywhere]';
            $statIc = 'inline-flex size-9 shrink-0 items-center justify-center rounded-md';
            $statSub = 'text-small leading-normal text-text-muted';
            $statVal = 'text-[calc(1.5rem+var(--user-text-boost))] font-bold leading-[1.3] text-text-strong';
            $statCols = [
                3 => '@min-[37.5rem]/tq:grid-cols-6 @min-[37.5rem]/tq:[&>*]:col-span-2 @max-[37.4375rem]/tq:[&>:last-child]:col-span-full',
                4 => '@min-[56.25rem]/tq:grid-cols-4',
                5 => '@min-[37.5rem]/tq:grid-cols-6 @min-[37.5rem]/tq:[&>*]:col-span-2 @min-[37.5rem]/tq:[&>:nth-child(n+4)]:col-span-3 @min-[56.25rem]/tq:grid-cols-5 @min-[56.25rem]/tq:[&>*]:col-auto @min-[56.25rem]/tq:[&>:nth-child(n+4)]:col-auto @max-[37.4375rem]/tq:[&>:last-child]:col-span-full',
            ];
            $figures = $stats['read'] !== null && $stats['read']['ok'] ? $stats['read']['data'] : null;
            $short = fn (int $n): string => \App\Modules\Admin\Support\Dashboard\StatCards::compact($n, $locale);
            $long = fn (int $n): string => \App\Modules\Admin\Support\Dashboard\StatCards::full($n, $locale);
            $postsName = $postSections[0] ?? __('dash.m_posts');
            $statFace = [
                'pages' => ['label' => __('dash.m_pages'), 'icon' => 'ri-file-text', 'url' => route('admin.entries.index', ['section' => 'pages'])],
                'posts' => ['label' => __('dash.m_posts'), 'icon' => 'ri-article', 'url' => $postsList()],
                'catalog' => ['label' => __('dash.m_prod'), 'icon' => 'ri-box-3', 'url' => route('admin.catalog.index'), 'lock' => 'dash.m_prod_lock_up'],
                'contacts' => ['label' => __('dash.m_ct'), 'icon' => 'ri-mail', 'url' => route('admin.forms.index'), 'lock' => 'dash.m_ct_lock_up'],
            ];
        @endphp
        <div class="grid grid-cols-2 gap-4 @max-[37.4375rem]/tq:gap-3 {{ $statCols[$statN] ?? '' }}" data-n="{{ $statN }}">
            @foreach ($statCards as $sc)
                @php
                    $k = $sc['key'];
                    $face = $statFace[$k];
                    $fig = null;
                    if ($figures !== null) {
                        $fig = match ($k) {
                            'pages' => ['val' => $short($figures['pages']), 'sub' => __('dash.m_pages_sub', ['n' => $short($figures['pages_public'])]),
                                'aria' => __('dash.m_pages_aria', ['total' => $long($figures['pages']), 'public' => $long($figures['pages_public'])])],
                            'posts' => ['val' => $short($figures['posts']),
                                'sub' => $postSections !== [] ? __('dash.m_posts_sub_in', ['n' => $short($figures['posts_public']), 'sections' => implode(', ', $postSections)]) : __('dash.m_posts_sub', ['n' => $short($figures['posts_public'])]),
                                'aria' => __('dash.m_posts_aria', ['total' => $long($figures['posts']), 'public' => $long($figures['posts_public']), 'list' => $postsName])],
                            'catalog' => ['val' => $short($figures['products']), 'sub' => __('dash.m_prod_sub', ['n' => $short($figures['products_public'])]),
                                'aria' => __('dash.m_prod_aria', ['total' => $long($figures['products']), 'public' => $long($figures['products_public'])])],
                            default => (function () use ($figures, $short, $long): array {
                                $dl = $figures['leads'] - $figures['leads_before'];
                                $none = $figures['leads'] === 0 && $figures['leads_before'] === 0;
                                $dir = $dl >= 0 ? 'up' : 'down';

                                return ['val' => $short($figures['leads']),
                                    'sub' => $none ? __('dash.m_ct_none') : __('dash.m_ct_'.$dir, ['n' => $short(abs($dl))]),
                                    'aria' => $none ? __('dash.m_ct_aria_none', ['n' => $long($figures['leads'])]) : __('dash.m_ct_aria_'.$dir, ['n' => $long($figures['leads']), 'd' => $long(abs($dl))])];
                            })(),
                        };
                    }
                @endphp
                <div class="{{ $card }}">
                    @if ($sc['locked'])
                        <div class="{{ $stat }}">
                            <span class="{{ $statHead }}">
                                <span class="{{ $statLab }}">{{ $face['label'] }}</span>
                                <span class="{{ $statIc }} bg-surface-hover text-text-muted" aria-hidden="true"><x-bs-admin::icon name="ri-lock" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                            </span>
                            <span class="{{ $statSub }}">{{ __($stats['upsell'] ? $face['lock'] : 'dash.st_lock_off') }}</span>
                            @if ($stats['upsell'] && $planOffer)
                                <x-bs-admin::plan-lock size="md" :href="$help['mailto']" :offer="true" :label="__('dash.st_upgrade')" class="shrink-0" />
                            @elseif ($stats['upsell'])
                                <span data-plan-lock-ask class="{{ $statSub }}">{{ __('admin.plan_lock.ask') }}</span>
                            @endif
                        </div>
                    @elseif ($fig === null)
                        <div class="flex flex-col">
                            <span class="{{ $statLab }} px-4 pt-4">{{ $face['label'] }}</span>
                            @include('admin::livewire.dashboard.card-error', ['card' => $k, 'label' => $face['label'], 'message' => __('dash.st_error'), 'pad' => 'px-4 pb-4 pt-0.5', 'figure' => true])
                        </div>
                    @else
                        <a id="tq-m-{{ $k }}" href="{{ $face['url'] }}" wire:navigate class="{{ $stat }} transition-colors hover:bg-surface-hover" aria-label="{{ $fig['aria'] }}">
                            <span class="{{ $statHead }}">
                                <span class="{{ $statLab }}">{{ $face['label'] }}</span>
                                <span class="{{ $statIc }} {{ $tones[''] }}" aria-hidden="true"><x-bs-admin::icon :name="$face['icon']" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                            </span>
                            <span class="{{ $statVal }}" aria-hidden="true">{{ $fig['val'] }}</span>
                            <span class="{{ $statSub }}" aria-hidden="true">{{ $fig['sub'] }}</span>
                        </a>
                    @endif
                </div>
            @endforeach
            @if ($storage !== null)
            @php
                $stRead = $storage['read'];
                $st = $stRead !== null && $stRead['ok'] ? $stRead['data'] : null;
            @endphp
            <div class="{{ $card }}">
                @if ($storage['locked'])
                    <div class="{{ $stat }}">
                        <span class="{{ $statHead }}">
                            <span class="{{ $statLab }}">{{ __('dash.st_label') }}</span>
                            <span class="{{ $statIc }} bg-surface-hover text-text-muted" aria-hidden="true"><x-bs-admin::icon name="ri-lock" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                        </span>
                        <span class="{{ $statSub }}">{{ __($storage['upsell'] ? 'dash.st_lock_up' : 'dash.st_lock_off') }}</span>
                        @if ($storage['upsell'] && $planOffer)
                            <x-bs-admin::plan-lock size="md" :href="$help['mailto']" :offer="true" :label="__('dash.st_upgrade')" class="shrink-0" />
                        @elseif ($storage['upsell'])
                            <span data-plan-lock-ask class="{{ $statSub }}">{{ __('admin.plan_lock.ask') }}</span>
                        @endif
                    </div>
                @elseif ($st === null)
                    <div class="flex flex-col">
                        <span class="{{ $statLab }} px-4 pt-4">{{ __('dash.st_label') }}</span>
                        @include('admin::livewire.dashboard.card-error', ['card' => 'storage', 'label' => __('dash.st_label'), 'message' => __('dash.st_error'), 'pad' => 'px-4 pb-4 pt-0.5', 'figure' => true])
                    </div>
                @else
                    @php
                        $stPct = Number::format($st['pct'], locale: $locale);
                        $stSay = ['pct' => $stPct, 'used' => $st['used'], 'limit' => $st['limit']];
                    @endphp
                    {{-- A link to the library for those who may open it; else the same figures as a plain block. --}}
                    @if ($storage['link'])
                    <a id="tq-m-storage" href="{{ route('admin.media.index') }}" wire:navigate
                       class="{{ $stat }} transition-colors hover:bg-surface-hover"
                       aria-label="{{ __($st['warn'] ? 'dash.st_aria_warn' : 'dash.st_aria', $stSay) }}">
                    @else
                    <div id="tq-m-storage" tabindex="-1" class="{{ $stat }}">
                        <span class="sr-only">{{ __($st['warn'] ? 'dash.st_text_warn' : 'dash.st_text', $stSay) }}</span>
                    @endif
                        <span class="{{ $statHead }}">
                            {{-- The plain block speaks its sentence above, so the label is not read twice. --}}
                            <span class="{{ $statLab }}" @unless ($storage['link']) aria-hidden="true"@endunless>{{ __('dash.st_label') }}</span>
                            <span class="{{ $statIc }} {{ $tones[''] }}" aria-hidden="true"><x-bs-admin::icon name="ri-hard-drive-2" class="size-[calc(1.125rem+var(--user-text-boost))]" /></span>
                        </span>
                        <span class="text-[calc(1.5rem+var(--user-text-boost))] font-bold leading-[1.3] text-text-strong" aria-hidden="true">{{ __('dash.st_val', ['pct' => $stPct]) }}</span>
                        <span class="{{ $statSub }}" aria-hidden="true">{{ __('dash.st_sub', ['used' => $st['used'], 'limit' => $st['limit']]) }}</span>
                        @if ($st['warn'])
                            <span class="{{ $chip }} {{ $tones['warn'] }}" aria-hidden="true"><x-bs-admin::icon name="ri-error-warning" class="size-ic-sm" />{{ __('dash.st_warn') }}</span>
                        @endif
                    @if ($storage['link'])
                    </a>
                    @else
                    </div>
                    @endif
                @endif
            </div>
            @endif
        </div>
    @endif

    {{-- Lượt xem website, with Làm nhanh and Cần giúp? beside it from 900px, below it before (board 02's tq-mid);
         the whole width when neither is there. --}}
    @php $beside = $quick !== [] || $helpCard; @endphp
    @if ($views !== null)
    <div @class(['grid grid-cols-1 gap-4', '@min-[56.25rem]/tq:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]' => $beside])>
        @include('admin::livewire.dashboard.views-chart')
    @endif
    {{-- Làm nhanh · Cần giúp? --}}
    @if ($beside)
    <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,16.25rem),1fr))] {{ $views !== null ? 'content-start' : 'items-start' }} gap-4">
        @if ($quick !== [])
            <section class="{{ $card }}" aria-labelledby="tq-h-quick" data-guide="dash-quick">
                <div class="{{ $ch }}"><h2 id="tq-h-quick" class="{{ $h2 }}">{{ __('dash.quick_title') }}</h2></div>
                <div class="grid grid-cols-[repeat(auto-fill,minmax(min(100%,10rem),1fr))] gap-2 p-4">
                    @foreach ($quick as $q)
                        <x-bs-admin::button variant="outline" color="neutral" :href="$q['url']" class="max-w-full shrink-0 w-full justify-start">
                            <x-bs-admin::icon :name="$q['icon']" class="size-ic" /><span>{{ $q['label'] }}</span>
                        </x-bs-admin::button>
                    @endforeach
                </div>
            </section>
        @endif
        @if ($helpCard)
        <section class="{{ $card }}" aria-labelledby="tq-h-help" @if ($helpSet) data-guide="dash-help" @endif>
            <div class="{{ $ch }}"><h2 id="tq-h-help" class="{{ $h2 }}">{{ __('dash.help_title') }}</h2></div>
            <div class="flex min-w-0 flex-col gap-2 p-4">
                @if ($helpSet)
                    <p class="{{ $ts }}">{{ __('dash.help_text') }}</p>
                    <x-bs-admin::support-rows :help="$help" />
                @endif
                @if ($start !== null && $startHidden)
                    <button type="button" wire:click="showStart" wire:loading.attr="disabled" wire:target="showStart"
                            class="min-h-hit self-start px-1 text-body font-semibold text-primary-text underline underline-offset-2">{{ __('dash.start_show') }}</button>
                @endif
                @if ($ggAway)
                    <button type="button" id="tq-gg-show" wire:click="showGoogleSteps" wire:loading.attr="disabled" wire:target="showGoogleSteps"
                            class="min-h-hit self-start px-1 text-body font-semibold text-primary-text underline underline-offset-2">{{ __('admin.gsteps.show') }}</button>
                @endif
            </div>
        </section>
        @endif
    </div>
    @endif
    @if ($views !== null)
    </div>
    @endif

    {{-- Duyệt bài · Bài của tôi · Nội dung gần đây · Hoạt động gần đây (no card while the log holds nothing) --}}
    @php $activityShow = $activity !== null && $activity['data'] !== []; @endphp
    @if ($review !== null || $mine !== null || $recent !== null || $activityShow)
        <div class="grid grid-cols-1 items-start gap-4 @min-[45rem]/tq:grid-cols-2">
            @if ($review !== null)
                <section class="{{ $card }}" aria-labelledby="tq-h-rev" data-guide="dash-review" x-data="{ tab: 'queue', keys: ['queue', 'mine', 'sched'], go(d) { const i = (this.keys.indexOf(this.tab) + d + this.keys.length) % this.keys.length; this.tab = this.keys[i]; this.$nextTick(() => document.getElementById('tq-tab-' + this.tab)?.focus()) }, to(i) { this.tab = this.keys[i]; this.$nextTick(() => document.getElementById('tq-tab-' + this.tab)?.focus()) } }">
                    <div class="{{ $ch }}">
                        <h2 id="tq-h-rev" tabindex="-1" class="{{ $h2 }}">{{ __('dash.rev_title') }}</h2>
                        @if ($rev !== null)
                            <span class="{{ $chip }} {{ $tones['warn'] }}"><x-bs-admin::icon name="ri-time" class="size-ic-sm" />{{ __('dash.rev_badge', ['n' => $revTabs['queue']['n']]) }}</span>
                        @endif
                    </div>
                    @if ($rev === null)
                        @include('admin::livewire.dashboard.card-error', ['card' => 'review', 'label' => __('dash.rev_title')])
                    @else
                        <div role="tablist" aria-label="{{ __('dash.rev_tabs_label') }}" class="flex flex-wrap gap-1 border-b border-border px-3">
                            @foreach ($revTabs as $key => $t)
                                <button type="button" role="tab" id="tq-tab-{{ $key }}" aria-controls="tq-rev-{{ $key }}"
                                        :aria-selected="tab === @js($key) ? 'true' : 'false'" :tabindex="tab === @js($key) ? 0 : -1"
                                        aria-selected="{{ $key === 'queue' ? 'true' : 'false' }}" tabindex="{{ $key === 'queue' ? 0 : -1 }}"
                                        x-on:click="tab = @js($key)" x-on:keydown.right.prevent="go(1)" x-on:keydown.left.prevent="go(-1)"
                                        x-on:keydown.home.prevent="to(0)" x-on:keydown.end.prevent="to(keys.length - 1)"
                                        class="-mb-px inline-flex min-h-control items-center gap-1.5 whitespace-nowrap border-b-2 border-transparent px-2 text-body font-semibold text-text-muted aria-selected:border-primary-text aria-selected:text-primary-text any-pointer-coarse:min-h-hit">
                                    {{ $t['label'] }}<span class="inline-flex min-h-[1.375rem] min-w-[1.375rem] items-center justify-center rounded-full bg-surface-hover px-1.5 text-caption font-bold text-text">{{ $t['n'] }}</span>
                                </button>
                            @endforeach
                        </div>
                        @foreach ($revTabs as $key => $t)
                            <div role="tabpanel" id="tq-rev-{{ $key }}" aria-labelledby="tq-tab-{{ $key }}" @if ($key !== 'queue') hidden @endif x-bind:hidden="tab !== @js($key)">
                                @forelse ($t['rows'] as $row)
                                    <div class="{{ $li }}">
                                        <span class="{{ $tic }} {{ $tones[$key === 'sched' ? 'info' : 'warn'] }}" aria-hidden="true"><x-bs-admin::icon :name="$typeIcon($row)" class="size-[calc(1.0625rem+var(--user-text-boost))]" /></span>
                                        <div class="flex min-w-0 flex-col gap-1">
                                            <div class="{{ $tt }}">{{ $row['title'] }}</div>
                                            <div class="{{ $lm }}">
                                                @if ($key === 'sched')
                                                    <x-bs-admin::status-pill status="scheduled">{{ __('entries.status_scheduled') }}</x-bs-admin::status-pill>
                                                    <span>{{ $meta([$row['section'], __('dash.sched_meta', ['when' => $stamp($row['published_at'])])]) }}</span>
                                                @else
                                                    <x-bs-admin::status-pill status="pending">{{ $statusLabel($row) }}</x-bs-admin::status-pill>
                                                    <span>{{ $meta([$row['section'], $row['author'], $ago($row['updated_at'])]) }}</span>
                                                @endif
                                            </div>
                                        </div>
                                        @if ($key === 'sched')
                                            <x-bs-admin::button variant="outline" color="neutral" :href="$row['url']" class="max-w-full shrink-0" aria-label="{{ __($row['edit'] ? 'dash.edit_aria' : 'dash.view_aria', ['title' => $row['title']]) }}">{{ __($row['edit'] ? 'dash.edit' : 'dash.view') }}</x-bs-admin::button>
                                        @else
                                            <x-bs-admin::button variant="outline" color="neutral" :href="route('admin.entries.review', ['bai' => $row['ulid']])" class="max-w-full shrink-0" aria-label="{{ __('dash.rev_btn_aria', ['title' => $row['title']]) }}">{{ __('dash.rev_btn') }}</x-bs-admin::button>
                                        @endif
                                    </div>
                                @empty
                                    <p class="{{ $empty }}">{{ $t['empty'] }}</p>
                                @endforelse
                                @if ($key === 'sched' && $schedMore > 0)
                                    <p class="{{ $empty }}">{{ __('dash.rev_more', ['n' => $num($schedMore)]) }}</p>
                                @endif
                                <div class="{{ $foot }}">
                                    @if ($key === 'sched')
                                        <x-bs-admin::button variant="outline" color="neutral" :href="$postsList(['tab' => 'scheduled'])" class="max-w-full shrink-0"><span>{{ __('dash.rev_foot_sched') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></x-bs-admin::button>
                                    @else
                                        <x-bs-admin::button variant="outline" color="neutral" :href="route('admin.entries.review')" class="max-w-full shrink-0"><span>{{ __('dash.rev_foot_inbox') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></x-bs-admin::button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    @endif
                </section>
            @endif

            @if ($mine !== null)
                <section class="{{ $card }}" aria-labelledby="tq-h-wr" data-guide="dash-mine">
                    <div class="{{ $ch }}"><h2 id="tq-h-wr" tabindex="-1" class="{{ $h2 }}">{{ __('dash.wr_title') }}</h2></div>
                    @if ($wr === null)
                        @include('admin::livewire.dashboard.card-error', ['card' => 'mine', 'label' => __('dash.wr_title')])
                    @else
                        <div class="flex min-w-0 flex-col gap-4 p-4">
                            @if ($wr['any'])
                                <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,8.125rem),1fr))] gap-2.5">
                                    @foreach ($wr['tiles'] as $status => $n)
                                        <a href="{{ $postsList(['tab' => $status, 'author' => [$me->ulid]]) }}" wire:navigate
                                           aria-label="{{ __('dash.wr_tile_aria', ['label' => __('entries.status_'.$status), 'n' => $num($n)]) }}"
                                           class="flex min-h-hit min-w-0 flex-col items-start gap-1.5 rounded-md border border-border bg-surface p-3 text-left transition-colors hover:bg-surface-hover">
                                            <span class="text-title font-bold leading-[1.3] text-text-strong" aria-hidden="true">{{ $num($n) }}</span>
                                            <span class="{{ $chip }} {{ $tones[$tileTone[$status] ?? ''] }}" aria-hidden="true"><x-bs-admin::icon :name="$tileIcon[$status] ?? 'ri-draft'" class="size-ic-sm" />{{ __('entries.status_'.$status) }}</span>
                                        </a>
                                    @endforeach
                                    @if ($wr['returned'] !== [])
                                        <a href="#tq-h-ret" aria-label="{{ __('dash.wr_tile_aria', ['label' => __('dash.wr_returned'), 'n' => $num(count($wr['returned']))]) }}"
                                           class="flex min-h-hit min-w-0 flex-col items-start gap-1.5 rounded-md border border-border bg-surface p-3 text-left transition-colors hover:bg-surface-hover">
                                            <span class="text-title font-bold leading-[1.3] text-text-strong" aria-hidden="true">{{ $num(count($wr['returned'])) }}</span>
                                            <span class="{{ $chip }} {{ $tones['danger'] }}" aria-hidden="true"><x-bs-admin::icon name="ri-arrow-go-back" class="size-ic-sm" />{{ __('dash.wr_returned') }}</span>
                                        </a>
                                    @endif
                                </div>
                            @endif
                            @if ($wr['returned'] !== [])
                                <div class="flex flex-col gap-2" data-guide="dash-returned">
                                    <h3 id="tq-h-ret" class="text-body font-semibold text-text-strong">{{ __('dash.wr_returned_title') }}</h3>
                                    <div class="rounded-md border border-border">
                                        @foreach ($wr['returned'] as $r)
                                            <div class="{{ $li }}">
                                                <span class="{{ $tic }} {{ $tones['danger'] }}" aria-hidden="true"><x-bs-admin::icon name="ri-arrow-go-back" class="size-[calc(1.0625rem+var(--user-text-boost))]" /></span>
                                                <div class="flex min-w-0 flex-col gap-1">
                                                    <div class="{{ $tt }}">{{ $r['title'] }}</div>
                                                    @if ($r['reason'] !== '')
                                                        <div class="text-small leading-normal text-text [overflow-wrap:anywhere]">{{ __('dash.wr_reason', ['reason' => $r['reason']]) }}</div>
                                                    @endif
                                                    <div class="{{ $lm }}"><span>{{ $r['by'] !== '' ? __('dash.wr_by', ['name' => $r['by'], 'when' => $ago($r['at'])]) : __('dash.wr_by_gone', ['when' => $ago($r['at'])]) }}</span></div>
                                                </div>
                                                <x-bs-admin::button variant="outline" color="neutral" :href="$r['url']" class="max-w-full shrink-0" aria-label="{{ __('dash.wr_fix_aria', ['title' => $r['title']]) }}">{{ __('dash.wr_fix') }}</x-bs-admin::button>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            @unless ($wr['any'])
                                <div class="flex flex-col items-start gap-2 {{ $ts }}">
                                    <span>{{ __('dash.wr_empty') }}</span>
                                    <a href="{{ $postsList() }}" wire:navigate class="{{ $ghost }}"><span>{{ __('dash.open_list') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></a>
                                </div>
                            @endunless
                        </div>
                        <div class="{{ $foot }}">
                            <a href="{{ $postsList(['author' => [$me->ulid]]) }}" wire:navigate class="{{ $ghost }}"><span>{{ __('dash.wr_all') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></a>
                        </div>
                    @endif
                </section>
            @endif

            @if ($recent !== null)
                <section class="{{ $card }}" aria-labelledby="tq-h-rec">
                    <div class="{{ $ch }}"><h2 id="tq-h-rec" tabindex="-1" class="{{ $h2 }}">{{ __($editor ? 'dash.rec_title_edit' : 'dash.rec_title_view') }}</h2></div>
                    @if (! $recent['ok'])
                        @include('admin::livewire.dashboard.card-error', ['card' => 'recent', 'label' => __($editor ? 'dash.rec_title_edit' : 'dash.rec_title_view')])
                    @else
                        <div>
                            @forelse ($recent['data'] as $row)
                                <div class="{{ $li }}">
                                    <span class="{{ $tic }} {{ $tones[''] }}" aria-hidden="true"><x-bs-admin::icon :name="$typeIcon($row)" class="size-[calc(1.0625rem+var(--user-text-boost))]" /></span>
                                    <div class="flex min-w-0 flex-col gap-1">
                                        <div class="{{ $tt }}">{{ $row['title'] }}</div>
                                        <div class="{{ $lm }}">
                                            <x-bs-admin::status-pill :status="$row['instead'] === [] ? 'draft' : $row['status']">{{ match (true) {
                                                $row['instead'] === [] => __('entries.status_not_public'),
                                                $row['instead'] !== null => __('entries.status_published_langs', ['names' => implode(', ', array_map(\App\Modules\Admin\Support\LangName::short(...), $row['instead']))]),
                                                default => __('entries.status_'.$row['status']),
                                            } }}</x-bs-admin::status-pill>
                                            <span>{{ $meta([$row['section'], $row['author'], $stamp($row['updated_at'])]) }}</span>
                                        </div>
                                    </div>
                                    <x-bs-admin::button variant="outline" color="neutral" :href="$row['url']" class="max-w-full shrink-0" aria-label="{{ __($row['edit'] ? 'dash.edit_aria' : 'dash.view_aria', ['title' => $row['title']]) }}">{{ __($row['edit'] ? 'dash.edit' : 'dash.view') }}</x-bs-admin::button>
                                </div>
                            @empty
                                <div class="{{ $empty }}">
                                    <span>{{ __($canCreate ? 'dash.rec_empty_create' : 'dash.rec_empty_view') }}</span>
                                    @if ($canCreate)
                                        <a href="{{ $postsList() }}" wire:navigate class="{{ $ghost }}"><span>{{ __('dash.open_list') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></a>
                                    @endif
                                </div>
                            @endforelse
                        </div>
                        <div class="{{ $foot }}">
                            <a href="{{ $postsList() }}" wire:navigate class="{{ $ghost }}"><span>{{ __('dash.rec_all') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></a>
                        </div>
                    @endif
                </section>
            @endif

            @if ($activityShow)
                <section class="{{ $card }}" aria-labelledby="tq-h-act">
                    <div class="{{ $ch }}"><h2 id="tq-h-act" tabindex="-1" class="{{ $h2 }}">{{ __('dash.act_title') }}</h2></div>
                    @if (! $activity['ok'])
                        @include('admin::livewire.dashboard.card-error', ['card' => 'activity', 'label' => __('dash.act_title')])
                    @else
                        <ol class="flex list-none flex-col p-4">
                            @foreach ($activity['data'] as $row)
                                {{-- the line runs from under one disc to the next; the last row has none --}}
                                <li class="relative grid grid-cols-[1.75rem_minmax(0,1fr)] gap-2.5 pb-3.5 before:absolute before:bottom-0.5 before:left-[0.8125rem] before:top-7 before:border-l before:border-border before:content-[''] last:pb-0 last:before:hidden">
                                    <x-bs-admin::avatar :name="$row['by']" quiet aria-hidden="true" />
                                    <div class="min-w-0">
                                        <div class="text-body leading-normal text-text [overflow-wrap:anywhere]"><b class="font-semibold text-text-strong">{{ $row['lead'] }}</b>{{ $row['what'] }}</div>
                                        <div class="{{ $ts }}">{{ $stamp($row['at']) }}</div>
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                        <div class="{{ $foot }}">
                            <a href="{{ route('admin.activity.index') }}" wire:navigate class="{{ $ghost }}"><span>{{ __('dash.act_all') }}</span><x-bs-admin::icon name="ri-arrow-right" class="size-ic" /></a>
                        </div>
                    @endif
                </section>
            @endif
        </div>
    @endif

    <x-bs-admin::toast :message="$toastMsg" :seq="$toastSeq" :tone="$toastTone" dismiss="closeToast" :undo="$toastUndo && $toastUndoAction !== '' ? $toastUndoAction : null" />
</div>
