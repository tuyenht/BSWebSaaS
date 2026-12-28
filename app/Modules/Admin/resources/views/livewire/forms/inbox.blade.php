@php
    use App\Modules\Admin\Support\DeviceLabel;
    use App\Modules\Admin\Support\Leads\LeadListQuery;
    use App\Modules\Forms\Support\FormFieldTypes;
    use App\Modules\Forms\Support\LeadAnswers;
    use App\Modules\Forms\Support\LeadRetention;
    use App\Modules\Forms\Support\LeadTrash;
    use App\Modules\Shared\Support\Cast;
    use Illuminate\Support\HtmlString;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $locale = app()->getLocale();
    $over = __('catalog.count_over');
    $num = fn (int $n): string => Number::format($n, locale: $locale);
    $countOf = fn (int $n): int|string => $n > $cap ? $over : $n;
    $fmt = fn (int|string $n): string => is_string($n) ? $n : $num($n);

    // The status of a lead: its words, icon and colours (the pill of a row and of the lead being read).
    // A lead in the Trash shows «Trong Thùng rác» in place of its status (which it keeps for «Khôi phục»),
    // and one held past the website's hourly ceiling «Bị giữ lại» in place of «Thư rác».
    $stIcons = ['new' => 'ri-mail-unread', 'read' => 'ri-mail-open', 'archived' => 'ri-check-double', 'spam' => 'ri-spam-2', 'held' => 'ri-time', 'trash' => 'ri-delete-bin'];
    $stTone = [
        'new' => 'bg-info-soft text-info-text',
        'read' => 'bg-surface-hover text-text',
        'archived' => 'bg-success-soft text-success-text',
        'spam' => 'bg-danger-soft text-danger-text',
        'held' => 'bg-warning-soft text-warning-text',
        'trash' => 'border border-dashed border-border-input bg-transparent text-text-muted',
    ];
    // «Sắp xếp» (board 16): the three orders are offered in every group; «Cần xử lý trước» reads as «Mới nhất trước» in a group that is one status
    $sorts = [
        ['key' => LeadListQuery::SORT_NEW, 'label' => __('leads.sort_new')],
        ['key' => LeadListQuery::SORT_OLD, 'label' => __('leads.sort_old')],
        ['key' => LeadListQuery::SORT_TODO, 'label' => __('leads.sort_todo')],
    ];
    $stOf = fn ($lead): string => $lead->deleted_at !== null ? 'trash' : ($lead->isHeld() ? 'held' : $lead->status);
    $pill = 'inline-flex min-h-[1.375rem] items-center gap-1 whitespace-nowrap rounded-full px-2 text-caption font-semibold leading-snug';

    // Status groups: every lead but spam, then each status (spam last), and the Trash at the far end,
    // never in "Khác". As board 16 draws the row: «Tất cả» without a number, «Mới» always in the row
    // with its number filled in the accent while new leads wait (none while there are none). The Filter
    // sheet's «Trạng thái» names every group with its number.
    // While spam filed on arrival (by the filter, or held) waits to be looked at (board 16, «Thư rác chưa xem lại»), «Thư rác» moves
    // up right after «Mới» and its number is that count, filled in deep amber; the Filter sheet stays as it is.
    $groups = [];
    $sheetGroups = [];
    $rowTabs = $spamUnread > 0 ? ['all', 'new', 'spam', ...array_values(array_diff(LeadListQuery::TABS, ['all', 'new', 'spam']))] : LeadListQuery::TABS;
    foreach (LeadListQuery::TABS as $key) {
        $sheetGroups[] = ['value' => $key, 'label' => __('leads.tab_'.$key), 'count' => $countOf($counts[$key] ?? 0)];
    }
    foreach ($rowTabs as $key) {
        $n = $counts[$key] ?? 0;
        if ($key === 'spam' && $spamUnread > 0) {
            $groups[] = ['key' => $key, 'label' => __('leads.tab_'.$key), 'count' => $spamUnread, 'review' => true,
                'count_title' => __('leads.spam_unread_title', ['n' => $num($spamUnread)]),
                'menu_count' => __('leads.spam_unread_menu', ['n' => $num($spamUnread)]), 'count_sr' => __('leads.spam_unread_sr')];

            continue;
        }
        $groups[] = ['key' => $key, 'label' => __('leads.tab_'.$key),
            'count' => match (true) { $key === 'all', $key === 'new' && $n === 0 => null, default => $countOf($n) },
            'pin' => $key === 'new', 'hot' => $key === 'new' && $n > 0];
    }
    $groups[] = ['key' => LeadListQuery::TRASH, 'label' => __('leads.tab_trash'), 'count' => $countOf($counts[LeadListQuery::TRASH] ?? 0), 'trash' => true];
    $sheetGroups[] = ['value' => LeadListQuery::TRASH, 'label' => __('leads.tab_trash'), 'count' => $countOf($counts[LeadListQuery::TRASH] ?? 0)];
    $groupLabel = $tab === 'all' ? null : __('leads.tab_'.$tab);

    // A form's name in the member's language (its first name otherwise).
    $formName = function ($form) use ($locale): string {
        $name = \App\Modules\Forms\Support\FormDraft::text($form?->name, $locale);

        return $name !== '' ? $name : __('leads.form_untitled');
    };
    $formsById = $forms->keyBy('id');

    // The filters: the site's own forms (disabled ones too), then the time the lead was sent.
    $formOptions = [];
    foreach ($forms as $form) {
        $formOptions[] = ['value' => $form->ulid, 'label' => $formName($form), 'count' => $formCounts === null ? null : ($formCounts[$form->id] ?? 0)];
    }
    $day = fn (string $date): string => $date === '' ? '…' : implode('/', array_reverse(explode('-', $date)));
    $whenLabels = ['' => __('entries.when_all'), 'today' => __('entries.when_today'), '7' => __('entries.when_days', ['n' => 7]), '30' => __('entries.when_days', ['n' => 30])];
    $whenText = $when === LeadListQuery::RANGE ? __('entries.when_range', ['from' => $day($from), 'to' => $day($to)]) : ($whenLabels[$when] ?? '');
    $sections = [
        ['key' => 'status', 'label' => __('leads.f_status'), 'icon' => 'ri-flag', 'model' => 'tab', 'value' => $tab, 'default' => 'all',
            'sheet' => true, 'class' => 'min-[900px]:hidden',
            'options' => $sheetGroups],
    ];
    if ($formOptions !== []) {
        $sections[] = ['key' => 'form', 'label' => __('leads.f_form'), 'icon' => 'ri-survey', 'model' => 'formF', 'multiple' => true, 'value' => $formF,
            'reset' => 'resetFilterGroup('.Js::from('form').')', 'options' => $formOptions];
    }
    $sections[] = ['key' => 'when', 'label' => __('leads.f_when'), 'icon' => 'ri-calendar', 'model' => 'when', 'value' => $when, 'default' => '', 'note' => __('leads.when_note'),
        'reset' => 'resetFilterGroup('.Js::from('when').')',
        'options' => array_map(fn (string $v): array => ['value' => $v, 'label' => $whenLabels[$v], 'count' => $countOf($whenCounts[$v] ?? 0)], LeadListQuery::WHEN),
        'range' => ['from' => 'from', 'to' => 'to', 'from_label' => __('entries.when_from'), 'to_label' => __('entries.when_to')]]
        + ($when === LeadListQuery::RANGE ? ['on' => true, 'summary' => $whenText, 'suffix' => ': '.$whenText] : []);

    // The active-filter line: "Group · Tìm thấy N trong M liên hệ · Bỏ lọc", a chip per form and for the time.
    $matchN = $counts[$tab] ?? 0;
    $narrowed = $filterCount > 0 || trim($search) !== '';
    $filtering = $tab !== 'all' || $narrowed;
    $chips = [];
    foreach ($forms->whereIn('ulid', $formF) as $form) {
        $chips[] = ['label' => $formName($form), 'icon' => 'ri-survey', 'remove' => 'removeForm('.Js::from($form->ulid).')',
            'aria' => __('leads.chip_form_aria', ['name' => $formName($form)])];
    }
    if ($when !== '') {
        $chips[] = ['label' => $whenText, 'icon' => 'ri-calendar', 'remove' => 'resetFilterGroup('.Js::from('when').')', 'aria' => __('leads.chip_when_aria', ['when' => $whenText])];
    }

    // Times in the site's own zone: "6 phút trước" today, the day and hour before that.
    $nowAt = $siteTime->now();
    $ago = function (?\DateTimeInterface $at) use ($siteTime, $nowAt, $locale): string {
        $t = $siteTime->forDisplay($at);
        if ($t === null) {
            return '';
        }

        return match (true) {
            $t->greaterThan($nowAt->subDay()) => $t->locale($locale)->diffForHumans($nowAt),
            $t->year === $nowAt->year => $t->format('d/m H:i'),
            default => $t->format('d/m/Y'),
        };
    };
    $at = fn (?\DateTimeInterface $at): string => $siteTime->forDisplay($at)?->format('d/m/Y H:i') ?? '';
    // a page address is linked only when it is a web address (it comes from the visitor's browser)
    $page = function (?string $url): array {
        $url = (string) $url;
        $web = preg_match('#^https?://#i', $url) === 1;
        $path = $web ? (parse_url($url, PHP_URL_PATH) ?: '/') : $url;

        return ['href' => $web ? $url : null, 'path' => (string) $path];
    };
    $digits = fn (?string $phone): string => preg_replace('/\D+/', '', (string) $phone) ?? '';
    // the row's excerpt: the message, else the form's first long answer
    $excerpt = function ($lead) use ($formsById): string {
        $data = Cast::arr($lead->data);
        $text = Cast::string($data['message'] ?? null);
        if ($text === '') {
            foreach ($formsById->get($lead->form_id)?->fields ?? [] as $field) {
                if ($field->type === 'textarea' && is_string($data[$field->key] ?? null)) {
                    $text = $data[$field->key];
                    break;
                }
            }
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    };

    // Ticking (a member who manages leads): the boxes, "Chọn tất cả" and the bar's three actions.
    $rowUlids = $rows->pluck('ulid')->all();
    $pickedN = count($picked);
    $allOn = $rowUlids !== [] && array_diff($rowUlids, array_keys($picked)) === [];
    $allState = $allOn ? true : (array_intersect($rowUlids, array_keys($picked)) !== [] ? 'mixed' : false);
    $selectCall = 'toggleSelect('.Js::from($rowUlids).')';
    // «Chọn tất cả» beside the search; «Chọn tất cả 15 liên hệ đang hiện» once it has a row of its own
    // (from 940 of the screen, board 16 .kl-sall then .kl-selall). Its name always says how many.
    $pickAllName = __('leads.select_all_aria', ['n' => $num(count($rowUlids))]);
    $pickAllWords = new HtmlString('<span class="@min-[58.75rem]/kl:hidden">'.e(__('leads.select_all')).'</span>'
        .'<span class="hidden @min-[58.75rem]/kl:inline">'.e($pickAllName).'</span>');
    $bulk = [];
    $bulkSkip = null;
    if ($canManage && $pickedN > 0) {
        $can = fn (array $from): int => count(array_filter($picked, fn (string $st): bool => in_array($st, $from, true)));
        foreach ([
            ['bulkRead', 'ri-mail-open', 'leads.bulk_read', $can(['new', 'archived'])],
            ['bulkDone', 'ri-check-double', 'leads.bulk_archived', $can(['new', 'read'])],
            ['bulkSpam', 'ri-spam-2', 'leads.bulk_spam', $can(['new', 'read', 'archived'])],
        ] as [$call, $icon, $key, $ok]) {
            $skip = $pickedN - $ok;
            $bulk[] = ['call' => $call, 'icon' => $icon, 'label' => __($key, ['count' => $num($ok)]), 'ok' => $ok,
                'title' => $ok === 0 ? __('leads.bulk_none') : ($skip > 0 ? __('leads.bulk_skip_title', ['count' => $num($skip)]) : '')];
            if ($skip > 0) {
                $bulkSkip = __('leads.bulk_skip_note');
            }
        }
    }

    // The lead being read.
    $d = null;
    if ($open !== null) {
        $answers = LeadAnswers::for($openForm, Cast::arr($open->data), $locale, withEmpty: true);
        $kv = array_values(array_filter($answers, fn (array $a): bool => ! $a['ticked']));
        // the contact columns the form had no row for still say what the visitor left
        foreach (['phone', 'email'] as $key) {
            if (! collect($kv)->contains('key', $key) && Cast::string($open->{$key}) !== '') {
                $kv[] = ['key' => $key, 'label' => __('forms.lead_field_'.$key), 'value' => Cast::string($open->{$key}), 'ticked' => false, 'wide' => false];
            }
        }
        $phone = Cast::string($open->phone);
        $email = Cast::string($open->email);
        $tel = $digits($phone);
        $agent = Cast::string($open->user_agent);
        $d = [
            'name' => Cast::string($open->name) !== '' ? Cast::string($open->name) : ($phone !== '' ? $phone : ($email !== '' ? $email : __('leads.no_name'))),
            'status' => $open->status,
            'chip' => $stOf($open),
            'held' => $open->isHeld(),
            // an application: the form takes a CV (the kind of its file field), whatever its name or code
            'asksCv' => (bool) $openForm?->fields->contains(fn ($field): bool => $field->type === FormFieldTypes::FILE && FormFieldTypes::fileKind($field) === 'cv'),
            'trashed' => $open->deleted_at !== null,
            'form' => $formName($openForm),
            'ago' => $ago($open->created_at),
            'when' => $at($open->created_at),
            // what the automatic filter judged; a held lead passed it
            'flagged' => $open->is_spam && ! $open->isHeld(),
            'phone' => $phone,
            'email' => $email,
            'tel' => $tel !== '' ? 'tel:'.$tel : null,
            'zalo' => $tel !== '' ? 'https://zalo.me/'.$tel : null,
            'mailto' => $email !== '' ? 'mailto:'.str_replace('%40', '@', rawurlencode($email)).'?subject='.rawurlencode(__('leads.mail_subject', ['form' => $formName($openForm)])) : null,
            'kv' => $kv,
            'consents' => array_values(array_filter($answers, fn (array $a): bool => $a['ticked'])),
            'page' => $page($open->source_url),
            'device' => $agent === '' ? '—' : (DeviceLabel::of($agent) ?? __('admin.audit.device_other')),
            'ip' => Cast::string($open->ip_address) !== '' ? Cast::string($open->ip_address) : '—',
        ];
    }
    $segs = [['new', 'ri-mail-unread'], ['read', 'ri-mail-open'], ['archived', 'ri-check-double']];
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $h2 = 'm-0 text-[calc(1.125rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]';
@endphp
<div class="leads group/kl @container/kl flex flex-col gap-4 max-[599.98px]:gap-2 [@media(max-height:500px)]:gap-2" data-open="{{ $opened ? '1' : '0' }}"
     x-on:leads-export-ready.window="window.location.assign($event.detail.url)"
     x-on:kl-file-gone.window="requestAnimationFrame(() => (document.getElementById('kl-att-h') ?? document.getElementById('kl-lead-h'))?.focus())">

    <x-bs-admin::screen-head :title="__('leads.title')" gap="0.5rem" :crumb="[['label' => __('leads.title')]]"
        :desc="__('leads.desc')" :mdesc="__('leads.mdesc')"
        :desc-link="auth()->user()?->can('forms.manage') ? ['label' => __('form_builder.title'), 'url' => route('admin.form-builder.index'), 'icon' => 'ri-survey'] : null"
        :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('leads', __('leads.title'))">
        @if ($canManage && ! $failed)
            <x-slot:more>
                {{-- ⋮ «Việc khác» of the whole list, beside the title on every width, for whoever manages
                     leads: «Tải danh sách về máy», never of the Trash (the file holds no lead in it), and
                     «Thời hạn lưu giữ liên hệ». Support staff signed in for a member never take that file:
                     the item stays, with why; they may open the period but not shorten it. --}}
                <x-bs-admin::list.actions head name="" :label="__('leads.more')" :title="__('leads.more_title')">
                    <x-slot:menu>
                        @if ($inTrash)
                            {{-- no download of the Trash --}}
                        @elseif ($support)
                            <x-bs-admin::list.menu-item icon="ri-download-2" :why="__('admin.support.locked')">{{ __('leads.export') }}</x-bs-admin::list.menu-item>
                        @else
                            <x-bs-admin::list.menu-item icon="ri-download-2" wire:click="openExport">{{ __('leads.export') }}</x-bs-admin::list.menu-item>
                        @endif
                        <x-bs-admin::list.menu-item icon="ri-time" wire:click="openRetention">{{ __('leads.ret_title') }}</x-bs-admin::list.menu-item>
                    </x-slot:menu>
                </x-bs-admin::list.actions>
            </x-slot:more>
        @endif
    </x-bs-admin::screen-head>

    {{-- A switched-off form: visitors cannot send it; its leads stay. «Bật lại» for whoever may change forms. --}}
    @foreach ($failed ? [] : $offForms as $off)
        <x-bs-admin::alert color="warning" role="status" data-state="form-off">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <x-bs-admin::icon name="ri-pause-circle" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                <span class="min-w-0 flex-[1_1_260px] [overflow-wrap:anywhere]">{{ __('leads.form_off_band', ['name' => $formName($off)]) }}</span>
                @can('update', $off)
                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="turnFormOn({{ Js::from($off->ulid) }})" wire:loading.attr="disabled" wire:target="turnFormOn">
                        <x-bs-admin::icon name="ri-play-circle" class="size-4" /> {{ __('leads.form_on') }}
                    </x-bs-admin::button>
                @else
                    <span>{{ __('leads.form_on_ask') }}</span>
                @endcan
            </div>
        </x-bs-admin::alert>
    @endforeach

    {{-- Board 16's trial strip: the month's free lead emails near their cap (info) or used up (warning). New
         leads are still kept and listed; only the email stops until the next month's first day. The website's
         owner gets «Xem gói nâng cấp» (the plan lock's way to a higher plan) when the locked card would offer it
         (upgrade invitation on, a support address), else nothing more; any other member the line asking the
         owner. Not on the error card. --}}
    @if ($trialMail !== null)
        <x-bs-admin::alert :color="$trialMail['out'] ? 'warning' : 'info'" role="status" data-state="trial-mail" :data-k="$trialMail['out'] ? 'out' : 'near'">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <x-bs-admin::icon :name="$trialMail['out'] ? 'ri-mail-forbid' : 'ri-mail-send'" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                <span class="min-w-0 flex-[1_1_260px] [overflow-wrap:anywhere]">
                    <b>{{ __($trialMail['out'] ? 'leads.trial_out_title' : 'leads.trial_near_title', ['used' => $trialMail['used'], 'cap' => $trialMail['cap'], 'month' => $trialMail['month'], 'month_name' => $trialMail['monthName']]) }}</b>
                    {{ __($trialMail['out'] ? 'leads.trial_out_text' : 'leads.trial_near_text', ['left' => $trialMail['left'], 'date' => $trialMail['next']]) }}
                </span>
                @if ($trialMail['owner'])
                    @if ($trialMail['upgrade'] !== '')
                        <x-bs-admin::plan-lock tone="primary" icon="ri-vip-crown" :href="$trialMail['upgrade']" :offer="true" />
                    @endif
                @else
                    <span>{{ __('leads.trial_ask') }}</span>
                @endif
            </div>
        </x-bs-admin::alert>
    @endif

    @if ($failed)
        <x-bs-admin::card flush role="alert" data-state="error" class="min-w-0">
            <div class="flex max-w-160 flex-col items-start gap-3 px-6 py-8">
                <x-bs-admin::icon name="ri-wifi-off" class="size-ic-xl text-primary-text" />
                <h2 class="{{ $h2 }}">{{ __('leads.error_title') }}</h2>
                <p class="m-0 text-body text-text [text-wrap:pretty]">{{ __('leads.error_text') }}</p>
                <x-bs-admin::button color="primary" wire:click="$refresh">
                    <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('leads.error_retry') }}
                </x-bs-admin::button>
            </div>
        </x-bs-admin::card>
    @elseif ($empty)
        <x-bs-admin::card flush role="status" data-state="empty" class="min-w-0">
            <div class="flex max-w-160 flex-col items-start gap-3 px-6 py-8">
                <x-bs-admin::icon name="ri-mail-open" class="size-ic-xl text-primary-text" />
                <h2 class="{{ $h2 }}">{{ __('leads.empty_title') }}</h2>
                <p class="m-0 text-body text-text [text-wrap:pretty]">{{ __('leads.empty_text') }}</p>
                <ol class="m-0 flex list-decimal flex-col gap-1.5 ps-5 text-body text-text">
                    <li>{{ __('leads.empty_step_1') }}</li>
                    <li>{{ __('leads.empty_step_2') }}</li>
                </ol>
                {{-- «Xem trang Liên hệ» while a page visitors open shows the contact form; «Đặt biểu mẫu vào
                     trang khác» (the «Biểu mẫu» screen) for whoever may change forms (board 16) --}}
                @php $toForms = auth()->user()?->can('forms.manage') ?? false; @endphp
                @if ($contactPage !== null || $toForms)
                    <div class="flex flex-wrap gap-2" data-empty-actions>
                        @if ($contactPage !== null)
                            <x-bs-admin::button color="primary" :href="$contactPage" :navigate="false" target="_blank" rel="noopener">
                                <x-bs-admin::icon name="ri-external-link" class="size-4" /> {{ __('leads.empty_view_page') }}<span class="sr-only">{{ __('leads.new_tab') }}</span>
                            </x-bs-admin::button>
                        @endif
                        @if ($toForms)
                            <x-bs-admin::button variant="outline" color="secondary" :href="route('admin.form-builder.index')">
                                <x-bs-admin::icon name="ri-survey" class="size-4" /> {{ __('leads.empty_place_form') }}
                            </x-bs-admin::button>
                        @endif
                    </div>
                @endif
            </div>
        </x-bs-admin::card>
    @else
    <div class="grid grid-cols-[minmax(0,1fr)] items-start gap-4 @min-[58.75rem]/kl:grid-cols-[minmax(21.25rem,25rem)_minmax(0,1fr)]">

        {{-- The list. Below 940px (the screen's own width) it gives way to the lead once one is opened. --}}
        <section aria-label="{{ __('leads.list_label') }}" class="{{ $card }} @container/lt flex flex-col @max-[58.74rem]/kl:group-data-[open=1]/kl:hidden">
            <x-bs-admin::group-row class="px-2" :groups="$groups" :active="$tab" model="tab" :label="__('leads.groups_label')" data-guide="tabs" />

            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 p-3">
                <div class="min-w-0 flex-[1_1_13.75rem]">
                    <x-bs-admin::search id="leads-search" :label="__('leads.search_label')" :placeholder="__('leads.search_hint')"
                        :clear-label="__('leads.search_clear')" clear-action="$set('search', '')" :clear-on="trim($search) !== ''" kbd wire:model.live.debounce.300ms="search" data-guide="search" />
                </div>
                {{-- In the narrow column beside the lead (from 940 of the screen) search and «Lọc» share the row and
                     «Chọn tất cả» drops under them (board 16 .kl-tools then .kl-selall) --}}
                @if ($canManage && $rowUlids !== [] && ! $inTrash)
                    <div class="min-w-0 @min-[58.75rem]/kl:order-last @min-[58.75rem]/kl:basis-full" data-lead-pick-all>
                        <x-bs-admin::list.check :checked="$allState" :label="$pickAllWords" :aria-label="$pickAllName" visible wire:click="{{ $selectCall }}" />
                    </div>
                @endif
                {{-- From 940 (the screen's own width) the list is the narrow column beside the lead: its filters
                     fold into the one «Lọc» button there too, opening as a panel under it (board 16) --}}
                <x-bs-admin::filter-panel opens="dropdown" class="ms-auto" :sections="$sections" :active="$filterCount" :active-narrow="$filterCount + ($tab !== 'all' ? 1 : 0)"
                    :split-at="['one' => '@min-[58.75rem]/kl:block', 'sections' => '@min-[58.75rem]/kl:hidden']"
                    clear="clearAllFilters" :clear-closes="true" :results="__('leads.show_n', ['n' => $fmt($countOf($matchN))])" :label="__('admin.list.filter')" />
                <x-bs-admin::sort-menu :options="$sorts" :active="$sort" :lit="$sort !== LeadListQuery::SORT_NEW" set="setSort" />
            </div>

            <x-bs-admin::filter-status class="-mt-1 mb-2 px-3" :group="$groupLabel"
                :summary="$narrowed && $total !== null ? __('leads.match_of', ['n' => $fmt($countOf($matchN)), 'm' => $fmt($countOf($total))]) : null"
                :chips="$chips" :clear="$narrowed ? 'clearAllFilters' : null" />

            @if ($pickedN > 0 && $bulk !== [])
                <x-bs-admin::list.bulk :label="__('leads.bulk_region')" :status="__('leads.bulk_selected', ['count' => $num($pickedN)])" :clear-label="__('leads.bulk_clear')" :skip="$bulkSkip">
                    @foreach ($bulk as $action)
                        <x-bs-admin::button size="sm" variant="soft" color="primary" :title="$action['title']" aria-disabled="{{ $action['ok'] > 0 ? 'false' : 'true' }}"
                            x-on:click="{{ $action['ok'] > 0 ? '$wire.'.$action['call'].'()' : '' }}">
                            <x-bs-admin::icon :name="$action['icon']" class="size-4" /> {{ $action['label'] }}
                        </x-bs-admin::button>
                    @endforeach
                </x-bs-admin::list.bulk>
            @endif

            {{-- «Tất cả» and «Mới»: leads filed in «Thư rác» since this member last opened it, saying how many are held (board 16) --}}
            @if ($spamUnread > 0 && in_array($tab, ['all', 'new'], true))
                <x-bs-admin::alert color="warning" role="status" class="mx-3 my-2" data-state="spam-unread">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <x-bs-admin::icon name="ri-spam-2" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                        <span class="min-w-0 flex-[1_1_150px] [overflow-wrap:anywhere]">{{ __(match (true) { $spamUnreadHeld === 0 => 'leads.spam_unread_band', $spamUnreadHeld < $spamUnread => 'leads.spam_unread_band_both', default => 'leads.spam_unread_band_held' }, ['n' => $num($spamUnread), 'held' => $num($spamUnreadHeld), 'bot' => $num(max(0, $spamUnread - $spamUnreadHeld))]) }}</span>
                        <x-bs-admin::button size="sm" variant="outline" color="secondary" class="shrink-0" wire:click="$set('tab', 'spam')">
                            {{ __('leads.spam_unread_go') }} <x-bs-admin::icon name="ri-arrow-right" class="size-4" />
                        </x-bs-admin::button>
                    </div>
                </x-bs-admin::alert>
            @endif

            {{-- «Thư rác»: the leads held in the last hour and not released yet (board 16 .kl-heldb); who may only view has no button to release them --}}
            @if ($tab === 'spam' && $heldHour > 0)
                <x-bs-admin::alert color="warning" role="status" class="mx-3 my-2" data-state="leads-held">
                    <div class="flex items-start gap-2">
                        <x-bs-admin::icon name="ri-time" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                        <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ $canManage ? __('leads.held_band', ['n' => $num($heldHour)]) : __('leads.held_band_view', ['n' => $num($heldHour), 'days' => LeadRetention::SPAM_DAYS]) }}</span>
                    </div>
                </x-bs-admin::alert>
            @endif

            <div wire:loading.delay.class="opacity-60" class="flex min-w-0 flex-col">
                @forelse ($rows as $lead)
                    @php
                        $isOn = $open !== null && $open->ulid === $lead->ulid;
                        $name = Cast::string($lead->name) !== '' ? Cast::string($lead->name) : __('leads.no_name');
                        $contact = array_values(array_filter([Cast::string($lead->phone), Cast::string($lead->email)]));
                        $rowPage = $page($lead->source_url)['path'];
                        $ticked = isset($picked[$lead->ulid]);
                        $rowSt = $stOf($lead);
                        $left = $lead->deleted_at !== null ? LeadTrash::daysLeft($lead->deleted_at, $nowAt) : null;
                        $pickable = $canManage && ! $inTrash;
                    @endphp
                    <div wire:key="lead-{{ $lead->ulid }}" data-lead="{{ $lead->ulid }}" @class([
                        'relative flex items-stretch border-t border-border',
                        'bg-primary-soft before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-primary-text' => $isOn,
                    ])>
                        @if ($pickable)
                            <div class="flex shrink-0 items-start justify-center ps-1 pt-1">
                                <x-bs-admin::list.check :checked="$ticked" :label="__('leads.select_named', ['name' => $name])" wire:click="toggleSelect({{ Js::from([$lead->ulid]) }})" />
                            </div>
                        @endif
                        <button type="button" wire:click="openLead({{ Js::from($lead->ulid) }})" @if ($isOn) aria-current="true" @endif
                            @class(['focus-ring flex min-w-0 flex-1 flex-col gap-[3px] border-0 bg-transparent py-2.5 pe-3 text-start text-body text-text hover:bg-surface-hover', 'ps-1' => $pickable, 'ps-4' => ! $pickable])>
                            <span class="flex min-w-0 flex-wrap items-baseline gap-x-2">
                                <span @class(['min-w-0 flex-[1_1_9em] text-text-strong [overflow-wrap:break-word]', 'font-bold' => $lead->status === 'new', 'font-semibold' => $lead->status !== 'new'])>{{ $name }}</span>
                                <span class="shrink-0 whitespace-nowrap text-caption text-text-muted">{{ $ago($lead->created_at) }}</span>
                            </span>
                            <span class="text-small text-text [overflow-wrap:anywhere]">{{ $contact !== [] ? implode(' · ', $contact) : __('leads.no_contact') }}</span>
                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-caption text-text-muted">
                                <span class="{{ $pill }} {{ $stTone[$rowSt] ?? $stTone['read'] }}"><x-bs-admin::icon :name="$stIcons[$rowSt] ?? 'ri-mail-open'" class="size-[calc(0.8125rem+var(--user-text-boost))]" />{{ __('leads.st_'.$rowSt) }}</span>
                                @if ($isFresh($lead))
                                    <span data-fresh class="inline-flex items-center whitespace-nowrap rounded-full bg-review px-1.5 text-caption font-semibold leading-normal text-on-review" title="{{ __('leads.spam_fresh_title') }}">{{ __('leads.spam_fresh') }}</span>
                                @endif
                                @if ($left !== null)
                                    <span class="whitespace-nowrap">{{ $left > 0 ? __('leads.trash_days_left', ['n' => $num($left)]) : __('leads.trash_goes_today') }}</span>
                                @endif
                                <span class="[overflow-wrap:anywhere]">{{ $formName($formsById->get($lead->form_id)) }}</span>
                                @if ($rowPage !== '')
                                    <span aria-hidden="true">·</span><span class="[overflow-wrap:anywhere]">{{ $rowPage }}</span>
                                @endif
                                @if (($nFiles = Cast::int($lead->files_count ?? 0)) > 0)
                                    <span aria-hidden="true">·</span><span class="inline-flex items-center gap-1 whitespace-nowrap"><x-bs-admin::icon name="ri-attachment-2" class="size-[calc(0.8125rem+var(--user-text-boost))]" />{{ trans_choice('leads.files_n', $nFiles, ['count' => $num($nFiles)]) }}</span>
                                @endif
                                @if ($lead->is_spam && $lead->status !== 'spam')
                                    <span class="inline-flex items-center gap-1 text-danger-text"><x-bs-admin::icon name="ri-shield-flash" class="size-[calc(0.8125rem+var(--user-text-boost))]" />{{ __('leads.flagged') }}</span>
                                @endif
                            </span>
                            @if (($text = $excerpt($lead)) !== '')
                                <span class="line-clamp-2 text-small text-text-muted [overflow-wrap:anywhere]"><span>{{ $text }}</span></span>
                            @endif
                        </button>
                    </div>
                @empty
                    <div class="flex flex-col items-center justify-center gap-2 border-t border-border px-4 py-12 text-center text-body text-text-muted">
                        <x-bs-admin::icon name="ri-search-eye" class="size-ic-xl text-text-faint" />
                        <span>{{ $narrowed ? __('leads.no_match') : ($inTrash ? __('leads.trash_empty') : __('leads.none_here')) }}</span>
                        @if ($narrowed)
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="clearAllFilters">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                        @endif
                    </div>
                @endforelse

                @if ($rows->count() < $matchN && $rows->count() < \App\Modules\Admin\Livewire\Forms\Inbox::MAX_ROWS)
                    <div class="flex flex-wrap items-center justify-center gap-2 border-t border-border p-3 text-small text-text-muted">
                        <span>{{ __('leads.shown_of', ['n' => $num($rows->count()), 'm' => $fmt($countOf($matchN))]) }}</span>
                        <x-bs-admin::button variant="outline" color="secondary" wire:click="loadMore" data-guide="older">
                            <x-bs-admin::icon name="ri-arrow-down" class="size-4" /> {{ __('leads.load_more') }}
                        </x-bs-admin::button>
                    </div>
                @endif
            </div>
        </section>

        {{-- The lead being read: a column of its own from 940px (it scrolls inside), the whole screen below once opened. --}}
        <section aria-label="{{ __('leads.detail_label') }}" class="{{ $card }} flex flex-col @max-[58.74rem]/kl:group-data-[open=0]/kl:hidden @min-[58.75rem]/kl:sticky @min-[58.75rem]/kl:top-[calc(var(--topbar-height)+var(--support-bar-h,0px)+1rem)] @min-[58.75rem]/kl:max-h-[calc(100dvh-var(--topbar-height)-var(--support-bar-h,0px)-2rem)]">
            @if ($d !== null)
                <div class="px-2 pt-2 @min-[58.75rem]/kl:hidden">
                    <x-bs-admin::button variant="ghost" color="secondary" wire:click="closeLead" x-init="$el.focus({ preventScroll: true })">
                        <x-bs-admin::icon name="ri-arrow-left" class="size-4" /> {{ __('leads.back') }}
                    </x-bs-admin::button>
                </div>
                <div class="flex flex-col gap-2 border-b border-border p-4">
                    <h2 id="kl-lead-h" tabindex="-1" class="{{ $h2 }} scroll-mt-2">{{ $d['name'] }}</h2>
                    <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 text-small text-text-muted">
                        @php $dSt = $d['chip']; @endphp
                        <span class="{{ $pill }} {{ $stTone[$dSt] ?? $stTone['read'] }}"><x-bs-admin::icon :name="$stIcons[$dSt] ?? 'ri-mail-open'" class="size-[calc(0.8125rem+var(--user-text-boost))]" />{{ __('leads.st_'.$dSt) }}</span>
                        <span>{{ __('leads.sent_via', ['form' => $d['form']]) }}</span>
                        <span>{{ $d['ago'] }}</span>
                    </div>
                    @if ($d['flagged'] && $d['status'] === 'spam')
                        <p class="m-0 flex items-start gap-1.5 text-small font-semibold text-danger-text"><x-bs-admin::icon name="ri-shield-flash" class="mt-0.5 size-4 shrink-0" />{{ __('leads.flagged') }}</p>
                    @elseif ($d['flagged'])
                        <p class="m-0 flex items-start gap-1.5 text-small text-text"><x-bs-admin::icon name="ri-shield-flash" class="mt-0.5 size-4 shrink-0 text-danger-text" />{{ __('leads.flagged_off') }}</p>
                    @endif
                    <div class="flex items-start gap-2 @max-[58.74rem]/kl:hidden">
                        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                            @if ($d['tel'])
                                <x-bs-admin::button color="primary" :href="$d['tel']" :navigate="false" data-guide="call"><x-bs-admin::icon name="ri-phone" class="size-4" /> {{ __('leads.call', ['phone' => $d['phone']]) }}</x-bs-admin::button>
                                <x-bs-admin::button variant="outline" color="secondary" :href="$d['zalo']" :navigate="false" target="_blank" rel="noopener"><x-bs-admin::icon name="ri-chat-3" class="size-4" /> {{ __('leads.zalo') }}</x-bs-admin::button>
                            @endif
                            @if ($d['mailto'])
                                <x-bs-admin::button variant="outline" color="secondary" :href="$d['mailto']" :navigate="false"><x-bs-admin::icon name="ri-mail-send" class="size-4" /> {{ __('leads.email') }}</x-bs-admin::button>
                            @endif
                        </div>
                        @if ($canManage)
                            @include('admin::livewire.forms.partials.lead-menu', ['status' => $d['status'], 'held' => $d['held'], 'trashed' => $d['trashed'], 'ulid' => $open->ulid, 'name' => $d['name']])
                        @endif
                    </div>
                    @if (! $d['tel'] && ! $d['mailto'])
                        <span class="text-small text-text-muted">{{ __('leads.no_contact_left') }}</span>
                    @endif
                </div>

                <div class="flex min-h-0 min-w-0 flex-col gap-4 p-4 @min-[58.75rem]/kl:flex-1 @min-[58.75rem]/kl:overflow-auto">
                    @if ($d['trashed'])
                        {{-- In the Trash: no status to change; «Khôi phục» for whoever manages leads. --}}
                        {{-- the words and «Khôi phục» on one line when there is room (the alert wraps its slot in a block) --}}
                        <x-bs-admin::alert color="warning" data-state="in-trash">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span class="min-w-0 flex-[1_1_15rem] text-body">{{ __('leads.trash_band', ['days' => $num(LeadTrash::DAYS)]) }}</span>
                                @if ($canManage)
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="restoreLead({{ Js::from($open->ulid) }})" wire:loading.attr="disabled" wire:target="restoreLead">
                                        <x-bs-admin::icon name="ri-arrow-go-back" class="size-4" /> {{ __('leads.restore') }}
                                    </x-bs-admin::button>
                                @endif
                            </div>
                        </x-bs-admin::alert>
                    @elseif ($d['held'])
                        {{-- «Bị giữ lại»: past the website's hourly ceiling, not judged spam; no file of it was kept --}}
                        <x-bs-admin::alert color="warning" data-state="held">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <x-bs-admin::icon name="ri-time" class="size-[min(1.5rem,calc(1.125rem+var(--user-text-boost)))] shrink-0" />
                                <span class="min-w-0 flex-[1_1_15rem] text-body"><b>{{ __('leads.held_title') }}</b> {{ __('leads.held_text') }} <b>{{ __('leads.held_files') }}</b> {{ __($d['asksCv'] ? 'leads.held_files_cv' : 'leads.held_files_again') }} {{ __('leads.held_purge', ['days' => LeadRetention::SPAM_DAYS]) }}</span>
                                @if ($canManage)
                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="setStatus({{ Js::from($open->ulid) }}, 'new')">
                                        <x-bs-admin::icon name="ri-inbox-unarchive" class="size-4" /> {{ __('leads.held_release') }}
                                    </x-bs-admin::button>
                                @endif
                            </div>
                        </x-bs-admin::alert>
                    @elseif ($d['status'] === 'spam')
                        <x-bs-admin::alert color="danger" class="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <span class="min-w-0 flex-[1_1_15rem] text-body">{{ __('leads.spam_note') }}</span>
                            @if ($canManage)
                                <x-bs-admin::button size="sm" variant="outline" color="secondary" wire:click="setStatus({{ Js::from($open->ulid) }}, 'read')">
                                    <x-bs-admin::icon name="ri-mail-check" class="size-4" /> {{ __('leads.not_spam') }}
                                </x-bs-admin::button>
                            @endif
                        </x-bs-admin::alert>
                    @elseif ($canManage)
                        <div class="flex flex-col gap-1.5">
                            <span class="text-small font-medium text-text-strong" id="leads-st-label">{{ __('leads.status_label') }}</span>
                            {{-- The shared segmented choice (board 16 .kl-stbox .sx-seg): one frame, the three steps side by
                                 side, each drawn at the row-control height with a 40 / 44 hit area (the shared `seg`, which also draws the chosen one from aria-checked); they wrap when the frame is too narrow. A radio group: one Tab stop on the
                                 chosen step, ← → (↑ ↓) choose the next one, as a radio group does. --}}
                            <div role="radiogroup" aria-labelledby="leads-st-label" class="seg self-start" data-lead-status
                                 x-on:keydown="const d = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[$event.key]; if (! d) return; $event.preventDefault(); const b = [...$el.querySelectorAll('[role=radio]')], n = b[(Math.max(0, b.indexOf(document.activeElement)) + d + b.length) % b.length]; n.focus(); n.click()">
                                @foreach ($segs as [$key, $icon])
                                    @php $isSt = $d['status'] === $key; @endphp
                                    <button type="button" role="radio" aria-checked="{{ $isSt ? 'true' : 'false' }}" tabindex="{{ $isSt ? '0' : '-1' }}"
                                        class="inline-flex items-center justify-center gap-1.5"
                                        wire:click="setStatus({{ Js::from($open->ulid) }}, {{ Js::from($key) }})">
                                        <x-bs-admin::icon :name="$icon" class="size-4 shrink-0" />{{ __('leads.st_'.$key) }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <dl class="m-0 grid grid-cols-[minmax(0,1fr)]">
                        @foreach ($d['kv'] as $row)
                            <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 border-t border-border py-2 text-body first:border-t-0 @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]">
                                <dt class="text-text-muted">{{ $row['label'] }}</dt>
                                @if ($row['value'] !== '')
                                    <dd class="m-0 whitespace-pre-wrap text-text-strong [overflow-wrap:anywhere]">{{ $row['value'] }}</dd>
                                @else
                                    <dd class="m-0 italic text-text-muted">{{ __('leads.not_filled') }}</dd>
                                @endif
                            </div>
                        @endforeach
                        @if ($d['page']['path'] !== '')
                            <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 border-t border-border py-2 text-body @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]">
                                <dt class="text-text-muted">{{ __('leads.page') }}</dt>
                                <dd class="m-0 text-text-strong [overflow-wrap:anywhere]">
                                    @if ($d['page']['href'])
                                        <a href="{{ $d['page']['href'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-hit items-center gap-1 text-primary-text hover:underline">{{ $d['page']['path'] }} <x-bs-admin::icon name="ri-external-link" class="size-4" /><span class="sr-only">{{ __('leads.new_tab') }}</span></a>
                                    @else
                                        {{ $d['page']['path'] }}
                                    @endif
                                </dd>
                            </div>
                        @endif
                        <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 border-t border-border py-2 text-body @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]">
                            <dt class="text-text-muted">{{ __('leads.sent_at') }}</dt>
                            <dd class="m-0 text-text-strong">{{ $d['when'] }}</dd>
                        </div>
                    </dl>

                    @include('admin::livewire.forms.partials.lead-source', ['source' => $source])

                    @if ($files !== [])
                        {{-- «Tệp đính kèm»: each file the visitor sent, kept or not. «Tải về» for a member
                             given the files permission; a support session never opens one. A CV says the day it goes
                             by itself, and who may erase the lead can delete it now: «Xoá» asks in the file's own
                             row, one question at a time (another lead starts with none), «Hủy» or Escape puts the
                             focus back on «Xoá», and neither closes it while the delete is on its way. --}}
                        <section wire:key="kl-att-{{ $open->ulid }}" class="flex min-w-0 flex-col gap-2" aria-labelledby="kl-att-h"
                            x-data="{
                                ask: '',
                                askFor(id) { this.ask = id; this.$nextTick(() => document.getElementById('kl-fn-' + id)?.focus()) },
                                keep() {
                                    const id = this.ask;
                                    if (id === '' || document.getElementById('kl-fn-' + id)?.disabled) { return }
                                    this.ask = '';
                                    this.$nextTick(() => document.getElementById('kl-fx-' + id)?.focus());
                                },
                            }" x-on:kl-file-gone.window="ask = ''" x-on:keydown.escape="if (ask !== '') { $event.stopPropagation(); keep() }">
                            <h3 id="kl-att-h" tabindex="-1" class="m-0 text-[calc(0.875rem+var(--user-text-boost))] font-semibold leading-[1.45] text-text-strong">{{ __('leads.files_title', ['n' => $num(count($files))]) }}</h3>
                            <ul class="m-0 flex list-none flex-col gap-2 p-0">
                                @foreach ($files as $file)
                                    @php $fileJs = Js::from($file['ulid']); $deletable = $canDeleteFile && $file['purge'] !== ''; @endphp
                                    <li class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md border border-border-strong bg-surface-muted px-3 py-2" wire:key="kl-f-{{ $file['ulid'] }}">
                                        <x-bs-admin::icon :name="$file['icon']" @class(['size-[calc(1.25rem+var(--user-text-boost))] shrink-0', 'text-danger-text' => $file['bad'], 'text-text-muted' => ! $file['bad']]) />
                                        <span class="flex min-w-0 flex-[1_1_12em] flex-col gap-1">
                                            <b class="font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $file['name'] }}</b>
                                            <small class="text-caption text-text-muted">{{ $file['meta'] }}</small>
                                            @if ($file['bad'])
                                                <span class="flex items-start gap-1 text-[calc(0.8125rem+var(--user-text-boost))] leading-[1.45] text-danger-text"><x-bs-admin::icon name="ri-error-warning" class="mt-px size-4 shrink-0" />{{ $file['reason'] }}</span>
                                            @elseif ($support)
                                                <span class="flex items-start gap-1 text-[calc(0.8125rem+var(--user-text-boost))] leading-[1.45] text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-px size-4 shrink-0" />{{ __('admin.support.locked') }}</span>
                                            @elseif (! $canFiles)
                                                <span class="flex items-start gap-1 text-[calc(0.8125rem+var(--user-text-boost))] leading-[1.45] text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-px size-4 shrink-0" />{{ __('leads.file_no_perm') }}</span>
                                            @endif
                                            @if ($file['purge'] !== '')
                                                <span class="flex items-start gap-1.5 text-[calc(0.8125rem+var(--user-text-boost))] leading-[1.45] text-text-muted"><x-bs-admin::icon name="ri-timer" class="mt-px size-4 shrink-0" /><span class="min-w-0">{{ trans_choice('leads.file_purge', $file['months'], ['count' => $file['months'], 'date' => $file['purge']]) }}</span></span>
                                            @endif
                                            @if ($deletable)
                                                <span role="group" aria-label="{{ __('leads.file_delete_group') }}" aria-describedby="kl-fq-{{ $file['ulid'] }}" x-show="ask === {{ $fileJs }}" x-cloak
                                                    class="mt-1.5 flex flex-wrap items-center gap-2 text-[calc(0.8125rem+var(--user-text-boost))] leading-[1.45] text-danger-text">
                                                    <span id="kl-fq-{{ $file['ulid'] }}">{{ __('leads.file_delete_ask') }}</span>
                                                    <x-bs-admin::button size="sm" variant="outline" color="secondary" id="kl-fn-{{ $file['ulid'] }}" x-on:click="keep()" wire:loading.attr="disabled" wire:target="deleteFile">{{ __('admin.cancel') }}</x-bs-admin::button>
                                                    <x-bs-admin::button size="sm" color="danger" wire:click="deleteFile({{ $fileJs }})" wire:loading.attr="aria-disabled" wire:target="deleteFile">
                                                        <x-bs-admin::icon name="ri-delete-bin" class="size-4" wire:loading.remove wire:target="deleteFile" />
                                                        <x-bs-admin::icon name="ri-loader-4" class="size-4 motion-safe:animate-spin" wire:loading wire:target="deleteFile" />
                                                        {{ __('leads.file_delete_ok') }}
                                                    </x-bs-admin::button>
                                                </span>
                                            @endif
                                        </span>
                                        @if (! $file['bad'] && ! $support && $canFiles)
                                            <x-bs-admin::button variant="outline" class="ms-auto shrink-0" :href="route('admin.forms.file', $file['ulid'])" :navigate="false" aria-label="{{ __('leads.file_download_aria', ['name' => $file['name']]) }}" title="{{ __('leads.file_download_aria', ['name' => $file['name']]) }}">
                                                <x-bs-admin::icon name="ri-download-2" class="size-4" /> {{ __('leads.file_download') }}
                                            </x-bs-admin::button>
                                        @endif
                                        @if ($deletable)
                                            <x-bs-admin::button variant="outline" color="danger" class="ms-auto shrink-0" id="kl-fx-{{ $file['ulid'] }}" x-show="ask !== {{ $fileJs }}" x-on:click="askFor({{ $fileJs }})" aria-label="{{ __('leads.file_delete_aria', ['name' => $file['name']]) }}" title="{{ __('leads.file_delete_aria', ['name' => $file['name']]) }}">
                                                <x-bs-admin::icon name="ri-delete-bin" class="size-4" /> {{ __('leads.file_delete') }}
                                            </x-bs-admin::button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif

                    @foreach ($d['consents'] as $consent)
                        <div role="note" aria-label="{{ __('leads.consent_label') }}" class="flex items-start gap-2.5 rounded-md border border-border-strong bg-surface-muted p-3">
                            <x-bs-admin::icon name="ri-shield-check" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-success-text" />
                            <div class="min-w-0">
                                <p class="m-0 text-body text-text-strong [overflow-wrap:anywhere]">{{ __('leads.consent_line', ['sentence' => $consent['value'], 'when' => $d['when']]) }}</p>
                                <small class="mt-1 block text-caption text-text-muted">{{ __('leads.consent_note') }}</small>
                            </div>
                        </div>
                    @endforeach

                    <details class="text-body">
                        <summary class="flex min-h-hit cursor-pointer items-center gap-1.5 font-medium text-primary-text"><x-bs-admin::icon name="ri-information" class="size-4" />{{ __('leads.tech') }}</summary>
                        <dl class="m-0 grid grid-cols-[minmax(0,1fr)]">
                            <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 py-2 @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]">
                                <dt class="text-text-muted">{{ __('leads.device') }}</dt>
                                <dd class="m-0 text-text-strong">{{ $d['device'] }}</dd>
                            </div>
                            <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-0.5 border-t border-border py-2 @min-[32.5rem]/kl:grid-cols-[9.375rem_minmax(0,1fr)]">
                                <dt class="text-text-muted">{{ __('leads.ip') }}</dt>
                                <dd class="m-0 text-text-strong [overflow-wrap:anywhere]">{{ $d['ip'] }}<br><span class="text-small text-text-muted">{{ __('leads.ip_note') }}</span></dd>
                            </div>
                        </dl>
                    </details>
                </div>
            @else
                <div class="flex flex-col items-center justify-center gap-2 px-4 py-12 text-center text-body text-text-muted">
                    <x-bs-admin::icon name="ri-mail" class="size-ic-xl text-text-faint" />
                    <span>{{ __('leads.pick_one') }}</span>
                </div>
            @endif
        </section>
    </div>

    {{-- Below 940px, the lead's call / Zalo / email buttons stay at the bottom of the screen while it is read. --}}
    @if ($d !== null && $opened)
        <div data-sticky-savebar class="sticky bottom-0 z-5 flex flex-wrap gap-2 rounded-b-md border-t border-border bg-surface px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] @min-[58.75rem]/kl:hidden">
            @if ($d['tel'])
                <x-bs-admin::button color="primary" class="min-h-12 min-w-[min(100%,max-content)] flex-1" :href="$d['tel']" :navigate="false" data-guide="call"><x-bs-admin::icon name="ri-phone" class="size-4" /> {{ __('leads.call', ['phone' => $d['phone']]) }}</x-bs-admin::button>
                <x-bs-admin::button variant="outline" color="secondary" class="min-h-12" :href="$d['zalo']" :navigate="false" target="_blank" rel="noopener" :aria-label="__('leads.zalo_aria')"><x-bs-admin::icon name="ri-chat-3" class="size-4" /> {{ __('leads.zalo_short') }}</x-bs-admin::button>
                @if ($d['mailto'])
                    <x-bs-admin::button variant="outline" color="secondary" class="min-h-12" :href="$d['mailto']" :navigate="false" :aria-label="__('leads.email_aria')"><x-bs-admin::icon name="ri-mail-send" class="size-4" /> {{ __('leads.email_short') }}</x-bs-admin::button>
                @endif
            @elseif ($d['mailto'])
                <x-bs-admin::button color="primary" class="min-h-12 min-w-[min(100%,max-content)] flex-1" :href="$d['mailto']" :navigate="false"><x-bs-admin::icon name="ri-mail-send" class="size-4" /> {{ __('leads.email_big') }}</x-bs-admin::button>
            @endif
            @if ($canManage)
                @include('admin::livewire.forms.partials.lead-menu', ['status' => $d['status'], 'held' => $d['held'], 'trashed' => $d['trashed'], 'ulid' => $open->ulid, 'name' => $d['name']])
            @endif
        </div>
    @endif
    @endif

    @if ($canManage && ! $failed && ! $support)
        @include('admin::livewire.forms.partials.export-dialog', ['exportN' => $fmt($countOf($counts[$tab] ?? 0))])
    @endif

    @if ($canManage && ! $failed)
        @include('admin::livewire.forms.partials.retention-dialog')
    @endif

    {{-- «Xóa theo yêu cầu của khách»: the lead goes at once, never to a Trash, and cannot be undone. --}}
    @if ($canManage)
        <x-bs-admin::confirm-dialog model="eraseOpen" :title="__('leads.erase_title', ['name' => $erasing['name'] ?? ''])" icon="ri-delete-bin-6" ok-icon="ri-delete-bin-6" danger
            :ok="__('leads.erase_ok')" confirm="confirmErase" cancel="cancelErase">
            <p class="m-0 [text-wrap:pretty]">{{ __('leads.erase_text_1') }}<strong>{{ __('leads.erase_text_2') }}</strong>{{ __('leads.erase_text_3') }}</p>
        </x-bs-admin::confirm-dialog>
    @endif

    <x-bs-admin::toast :message="$toastMsg" :tone="$toastTone" :seq="$toastSeq" dismiss="closeToast" :undo="$undoOp !== null ? 'undoLast' : null" :raised="$pickedN > 0 && $bulk !== []" />
</div>
