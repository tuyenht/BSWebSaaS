@php
    use App\Modules\Admin\Support\DisplayName;
    use App\Modules\Admin\Support\Staff\PlatformStaffDirectory as Directory;
    use App\Modules\Admin\Support\Staff\PlatformStaffEntry as Entry;
    use App\Modules\Admin\Support\Staff\PlatformStaffWords as Words;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $h2 = 'm-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong';
    $glyph = 'size-[1.15em] shrink-0';
    $busy = 'search,tab,role,per,older,newer,pickRole,clearFilters';
    $tabs = array_map(fn (string $key): array => ['key' => $key, 'label' => __('staff.tab_'.$key), 'count' => $data?->tabs[$key]], Directory::TABS);
    $chips = [['key' => '', 'label' => __('staff.any_group'), 'count' => $data?->anyRole]];
    foreach (array_keys(Words::ICONS) as $key) {
        $chips[] = ['key' => $key, 'label' => Words::group($key), 'count' => $data?->roles[$key] ?? null];
    }
    $filtering = trim($search) !== '' || $role !== '';
    $alone = $data !== null && $data->total <= 1 && ! $filtering;
    $statuses = [
        Entry::ACTIVE => ['active', __('staff.status_active')],
        Entry::PENDING => ['staff-invited', __('staff.status_pending')],
        Entry::EXPIRED => ['invite-expired', __('staff.status_expired')],
        // the link is refused and mailing it again revives it, as with one out of time
        Entry::SENDER_LOST_RIGHT => ['invite-expired', __('staff.status_expired')],
    ];
    $last = function (Entry $e) use ($siteTime, $data): string {
        if ($e->isInvitation()) {
            return __('staff.invited_on', ['date' => $siteTime->forDisplay($e->sentAt)?->format('d/m/Y') ?? '—']);
        }
        $at = $siteTime->forDisplay($e->lastSignInAt);
        if ($at === null) {
            return __($data->signInsKnown ? 'staff.last_never' : 'staff.last_unknown');
        }
        $today = $siteTime->forDisplay(now());

        return match (true) {
            $at->isSameDay($today) => __('staff.last_today', ['time' => $at->format('H:i')]),
            $at->isSameDay($today->copy()->subDay()) => __('staff.last_yesterday', ['time' => $at->format('H:i')]),
            default => $at->format('d/m/Y H:i'),
        };
    };
@endphp
<div class="flex flex-col gap-4">
    @if (! $allowed)
        <h1 class="sr-only">{{ __('staff.title') }}</h1>
        <div class="flex flex-col items-start gap-3 rounded-md border border-border bg-surface px-4 py-5 shadow-card">
            <x-bs-admin::icon name="ri-lock" class="size-[calc(1.75rem+var(--user-text-boost))] text-text-muted" />
            <h2 class="{{ $h2 }}">{{ __('staff.noperm_title') }}</h2>
            <p class="m-0 max-w-[62ch] text-body">{{ __('staff.noperm_text', ['group' => $ownGroup]) }}</p>
        </div>
    @else
        <x-bs-admin::screen-head :title="__('staff.title')" :crumb="[['label' => __('staff.title')]]" :desc="__('staff.desc')"
            :guide="\App\Modules\Admin\Support\Guide\ScreenGuide::print('staff', __('staff.title'))">
            <x-bs-admin::button color="primary" class="shrink-0" wire:click="openInvite" aria-haspopup="dialog" title="{{ __('staff.invite_tip') }}" data-guide="add" :label="__('staff.invite')" :short="__('staff.invite_short')">
                <x-bs-admin::icon name="ri-user-add" :class="$glyph" />
            </x-bs-admin::button>
        </x-bs-admin::screen-head>

        <section class="@container/sg min-w-0 rounded-md border border-border bg-surface shadow-card" aria-label="{{ __('staff.groups_label') }}">
            <div class="grid grid-cols-1 @min-[56.25rem]/sg:grid-cols-3">
                @foreach (Words::ICONS as $key => $icon)
                    <div class="flex min-w-0 items-start gap-2.5 border-b border-border px-4 py-3 last:border-b-0 @min-[56.25rem]/sg:border-e @min-[56.25rem]/sg:border-b-0 @min-[56.25rem]/sg:last:border-e-0">
                        <x-bs-admin::icon :name="$icon" class="mt-0.5 size-[calc(1.125rem+var(--user-text-boost))] shrink-0 text-primary-text" />
                        <div class="min-w-0">
                            <b class="block text-body font-semibold text-text-strong">{{ $data === null ? Words::group($key) : __('staff.group_count', ['group' => Words::group($key), 'n' => $num($data->groups[$key] ?? 0)]) }}</b>
                            <span class="text-small text-text-muted">{{ __('staff.what_'.$key) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <x-bs-admin::count-tabs :tabs="$tabs" :active="$tab" model="tab" panel="staff-panel" :label="__('staff.tabs_label')" />

        <div id="staff-panel" role="tabpanel" aria-labelledby="staff-panel-tab-{{ $tab }}" class="flex min-w-0 flex-col gap-4">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <div class="min-w-0 flex-[1_1_16.25rem] text-body min-[600px]:max-w-105">
                    <x-bs-admin::search id="staff-search" :label="__('staff.search_label')" :placeholder="__('staff.search_hint')" maxlength="100" wire:model.live.debounce.300ms="search" />
                </div>
                <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('staff.chips_label') }}">
                    @foreach ($chips as $c)
                        <button type="button" wire:key="staff-chip-{{ $c['key'] }}" wire:click="pickRole({{ Js::from($c['key']) }})" aria-pressed="{{ $role === $c['key'] ? 'true' : 'false' }}"
                                class="inline-flex min-h-control items-center gap-1.5 rounded-full border border-border-input bg-surface px-3 text-small text-text-strong transition-colors hover:bg-surface-hover aria-pressed:border-primary-text aria-pressed:bg-primary-text/10 aria-pressed:font-semibold aria-pressed:text-primary-text any-pointer-coarse:min-h-hit">
                            {{ $c['label'] }}
                            @if ($c['count'] !== null)<b class="font-semibold text-text-muted">{{ $num($c['count']) }}</b>@endif
                        </button>
                    @endforeach
                </div>
            </div>

            <div role="status" @class(['sr-only' => ! $filtering])>
                @if ($filtering && $data !== null)
                    <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-small">
                        <span class="text-text-muted">{{ __('staff.matching', ['n' => $num($data->matching), 'total' => $num($data->total)]) }}</span>
                        <x-bs-admin::button size="sm" variant="ghost" color="primary" wire:click="clearFilters">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                    </p>
                @endif
            </div>

            <p wire:loading.delay wire:target="{{ $busy }}" class="sr-only" role="status">{{ __('staff.loading') }}</p>
            <div class="min-w-0 rounded-md border border-border bg-surface shadow-card">
                @if ($data === null)
                    <div role="alert" class="flex flex-col items-start gap-3 px-4 py-5">
                        <h2 class="{{ $h2 }}">{{ __('staff.failed_title') }}</h2>
                        <p class="m-0 max-w-[62ch] text-body">{{ __('staff.failed_text') }}</p>
                        <x-bs-admin::button wire:click="$refresh"><x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.list.retry') }}</x-bs-admin::button>
                    </div>
                @else
                    @if ($alone)
                        <div class="flex flex-col items-start gap-3 border-b border-border px-4 py-5">
                            <h2 class="{{ $h2 }}">{{ __('staff.alone_title') }}</h2>
                            <p class="m-0 max-w-[62ch] text-body">{{ __('staff.alone_text') }}</p>
                            <x-bs-admin::button wire:click="openInvite" aria-haspopup="dialog"><x-bs-admin::icon name="ri-user-add" class="size-4" />{{ __('staff.invite') }}</x-bs-admin::button>
                        </div>
                    @endif
                    @if ($data->entries === [])
                        <div class="flex flex-col items-start gap-3 px-4 py-5">
                            <h2 class="{{ $h2 }}">{{ __('staff.nomatch_title') }}</h2>
                            <p class="m-0 max-w-[62ch] text-body">{{ __('staff.nomatch_text') }}</p>
                            <x-bs-admin::button variant="outline" color="secondary" wire:click="clearFilters">{{ __('admin.list.clear_filters') }}</x-bs-admin::button>
                        </div>
                    @else
                        <x-bs-admin::list kind="facts" data-cols="staff" :label="__('staff.list_label')" :busy="$busy">
                            <x-bs-admin::list.head>
                                <x-bs-admin::list.cell head col="main">{{ __('staff.col_person') }}</x-bs-admin::list.cell>
                                <x-bs-admin::list.cell head col="f1">{{ __('staff.col_group') }}</x-bs-admin::list.cell>
                                <x-bs-admin::list.cell head col="f2">{{ __('staff.col_step2') }}</x-bs-admin::list.cell>
                                <x-bs-admin::list.cell head col="f3">{{ __('staff.col_last') }}</x-bs-admin::list.cell>
                                <x-bs-admin::list.cell head col="st">{{ __('staff.col_status') }}</x-bs-admin::list.cell>
                                <x-bs-admin::list.cell head col="act">{{ __('staff.col_actions') }}</x-bs-admin::list.cell>
                            </x-bs-admin::list.head>
                            @foreach ($data->entries as $e)
                                @php
                                    $isAbove = in_array($e->role, $above, true);
                                    $why = Words::lock('change', $e->name, $e->isMe, $sole === $e->ulid, $isAbove);
                                    $whyRemove = Words::lock('remove', $e->name, $e->isMe, $sole === $e->ulid, $isAbove);
                                    [$pill, $pillText] = $statuses[$e->status];
                                    $step2 = $e->isInvitation() ? 'first' : ($e->hasApp ? 'app' : 'email');
                                    $takeOff = __($e->isInvitation() ? 'staff.revoke_menu' : 'staff.remove_menu');
                                @endphp
                                <x-bs-admin::list.row wire:key="staff-{{ $e->ulid }}">
                                    <x-bs-admin::list.cell col="main">
                                        <div class="flex min-w-0 items-center gap-2.5">
                                            <span aria-hidden="true" class="inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-primary-text/12 text-small font-semibold text-primary-text">{{ DisplayName::initials($e->name) }}</span>
                                            <div class="min-w-0">
                                                <div class="text-body font-semibold leading-[1.45] text-text-strong [overflow-wrap:anywhere]">{{ $e->name }}@if ($e->isMe)<span class="ms-1.5 inline-block rounded bg-surface-hover px-1.5 text-caption font-semibold text-text">{{ __('staff.you') }}</span>@endif</div>
                                                <div class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $e->email }}</div>
                                            </div>
                                        </div>
                                    </x-bs-admin::list.cell>
                                    <x-bs-admin::list.cell col="st"><x-bs-admin::status-pill :status="$pill">{{ $pillText }}</x-bs-admin::status-pill></x-bs-admin::list.cell>
                                    <span class="list-brk" aria-hidden="true"></span>
                                    <x-bs-admin::list.cell col="f1">{{ Words::group($e->role) }}</x-bs-admin::list.cell>
                                    <x-bs-admin::list.cell col="f2"><x-bs-admin::status-pill :status="'step2-'.$step2">{{ __('staff.step2_'.$step2) }}</x-bs-admin::status-pill></x-bs-admin::list.cell>
                                    <x-bs-admin::list.cell col="f3">{{ $last($e) }}</x-bs-admin::list.cell>
                                    <x-bs-admin::list.cell col="act">
                                        <x-bs-admin::list.actions :name="$e->name" :title="__('staff.menu_title', ['name' => $e->name])" :label="__('staff.menu_label', ['name' => $e->name])">
                                            @if ($why === '')
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" data-row-btn aria-haspopup="dialog" wire:click="openGroup({{ Js::from($e->ulid) }})">
                                                    <x-bs-admin::icon name="ri-group" class="size-4" />{{ __('staff.change_group') }}
                                                </x-bs-admin::button>
                                            @else
                                                <x-bs-admin::button size="sm" variant="outline" color="secondary" data-row-btn aria-disabled="true" aria-describedby="staff-why-{{ $e->ulid }}">
                                                    <x-bs-admin::icon name="ri-lock" class="size-4" />{{ __('staff.change_group') }}
                                                </x-bs-admin::button>
                                            @endif
                                            <x-slot:menu>
                                                @if ($e->isInvitation())
                                                    @if ($isAbove)
                                                        <x-bs-admin::list.menu-item icon="ri-lock" :why="$why">{{ __('staff.resend') }}</x-bs-admin::list.menu-item>
                                                    @else
                                                        <x-bs-admin::list.menu-item icon="ri-mail-send" wire:click="resend({{ Js::from($e->ulid) }})">{{ __('staff.resend') }}</x-bs-admin::list.menu-item>
                                                    @endif
                                                    <x-bs-admin::list.menu-sep />
                                                @endif
                                                @if ($whyRemove === '')
                                                    <x-bs-admin::list.menu-item icon="ri-user-unfollow" danger aria-haspopup="dialog" wire:click="openRemove({{ Js::from($e->ulid) }})">{{ $takeOff }}</x-bs-admin::list.menu-item>
                                                @else
                                                    <x-bs-admin::list.menu-item icon="ri-lock" :why="$whyRemove">{{ $takeOff }}</x-bs-admin::list.menu-item>
                                                @endif
                                            </x-slot:menu>
                                        </x-bs-admin::list.actions>
                                    </x-bs-admin::list.cell>
                                    @if ($why !== '')
                                        <x-bs-admin::list.cell col="full">
                                            <p id="staff-why-{{ $e->ulid }}" class="m-0 flex items-start gap-1.5 text-caption text-text-muted"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-[1.15em] shrink-0" /><span>{{ $why }}</span></p>
                                        </x-bs-admin::list.cell>
                                    @endif
                                </x-bs-admin::list.row>
                            @endforeach
                        </x-bs-admin::list>
                        <x-bs-admin::list.pager :newer="$data->page > 1 ? (string) ($data->page - 1) : null" :older="$data->page < $data->pages ? (string) ($data->page + 1) : null"
                            :sizes="Directory::PER_PAGE" model="per" :label="__('staff.pager')" :per-label="__('staff.per_page')" :prev="__('staff.prev')" :next="__('staff.next')">
                            <span class="ms-auto text-small text-text-muted">{{ __('staff.page_of', ['page' => $num($data->page), 'pages' => $num($data->pages)]) }}</span>
                        </x-bs-admin::list.pager>
                    @endif
                @endif
            </div>
        </div>

        <x-bs-admin::modal model="groupOpen" size="form" :title="__('staff.group_title', ['name' => $targetName])"
            :subtitle="$targetRole !== '' ? __(match (true) { $targetEmail === '' => 'staff.group_sub', $targetExpired => 'staff.group_sub_expired', default => 'staff.group_sub_invite' }, ['group' => Words::group($targetRole)]) : null" :close-label="__('staff.group_close')">
            <div class="flex flex-col gap-2" role="radiogroup" aria-label="{{ __('staff.new_group') }}">
                @foreach (array_diff(array_keys(Words::ICONS), $above) as $key)
                    <x-bs-admin::option-row wire:key="staff-new-{{ $key }}">
                        <input type="radio" name="staff-new" value="{{ $key }}" wire:model.live="newRole">
                        <span class="min-w-0"><b class="block font-semibold text-text-strong">{{ Words::group($key) }}</b><span class="text-small text-text-muted">{{ __('staff.what_'.$key) }}</span></span>
                    </x-bs-admin::option-row>
                @endforeach
            </div>
            @if ($groupError !== '')
                <x-bs-admin::alert color="danger" icon="ri-error-warning">{{ $groupError }}</x-bs-admin::alert>
            @endif
            <x-slot:footer>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
                @if ($newRole === $targetRole || $newRole === '')
                    <x-bs-admin::button aria-disabled="true" wire:key="staff-save-off"><x-bs-admin::icon name="ri-check" class="size-4" />{{ __('staff.group_same') }}</x-bs-admin::button>
                @else
                    <x-bs-admin::button wire:key="staff-save-on" wire:click="changeGroup" wire:loading.attr="disabled" wire:target="changeGroup"><x-bs-admin::icon name="ri-check" class="size-4" />{{ __('staff.group_save', ['group' => Words::group($newRole)]) }}</x-bs-admin::button>
                @endif
            </x-slot:footer>
        </x-bs-admin::modal>

        <x-bs-admin::modal model="inviteOpen" size="form" :title="__('staff.invite')" :subtitle="__('staff.invite_sub')" :close-label="__('staff.invite_close')">
            {{-- closing the tab over a half-filled invitation asks first --}}
            <form id="staff-invite" wire:submit="sendInvite" novalidate class="contents"
                  x-on:beforeunload.window="$wire.inviteOpen && [...$el.querySelectorAll('input.field')].some((i) => i.value.trim()) && $event.preventDefault()">
                <div>
                    <label for="staff-email" class="mb-1.5 block text-body font-medium text-text-strong">{{ __('staff.email') }} <span class="text-danger-text" aria-hidden="true">*</span><span class="sr-only">{{ __('staff.required') }}</span></label>
                    <input id="staff-email" type="email" inputmode="email" autocomplete="off" autofocus maxlength="255" wire:model.blur="inviteEmail" placeholder="{{ Words::exampleEmail() }}"
                           class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" aria-invalid="{{ $errors->has('inviteEmail') ? 'true' : 'false' }}" @error('inviteEmail') aria-describedby="staff-email-err" @enderror>
                    @error('inviteEmail')<x-bs-admin::field-error id="staff-email-err">{{ $message }}</x-bs-admin::field-error>@enderror
                </div>
                <div>
                    <label for="staff-name" class="mb-1.5 block text-body font-medium text-text-strong">{{ __('staff.name') }}</label>
                    <input id="staff-name" type="text" autocomplete="off" maxlength="120" wire:model="inviteName" placeholder="{{ __('staff.name_example') }}" class="field block w-full rounded border border-border-input bg-surface px-3 text-text placeholder:text-placeholder transition-colors focus:border-primary-text aria-invalid:border-danger-text" aria-describedby="staff-name-hint">
                    <p id="staff-name-hint" class="m-0 mt-1 text-small text-text-muted">{{ __('staff.name_hint') }}</p>
                </div>
                <div class="flex flex-col gap-2" role="radiogroup" aria-labelledby="staff-group-lab">
                    <span id="staff-group-lab" class="text-body font-medium text-text-strong">{{ __('staff.col_group') }} <span class="text-danger-text" aria-hidden="true">*</span></span>
                    @foreach (array_diff(array_keys(Words::ICONS), $above) as $key)
                        <x-bs-admin::option-row wire:key="staff-inv-{{ $key }}">
                            <input type="radio" name="staff-inv" value="{{ $key }}" wire:model="inviteRole">
                            <span class="min-w-0"><b class="block font-semibold text-text-strong">{{ Words::group($key) }}</b><span class="text-small text-text-muted">{{ __('staff.what_'.$key) }}</span></span>
                        </x-bs-admin::option-row>
                    @endforeach
                    @error('inviteRole')<x-bs-admin::field-error>{{ $message }}</x-bs-admin::field-error>@enderror
                </div>
                <x-bs-admin::alert color="info" icon="ri-shield-keyhole" role="note">{{ __('staff.invite_note') }}</x-bs-admin::alert>
            </form>
            <x-slot:footer>
                <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
                <x-bs-admin::button type="submit" form="staff-invite" wire:loading.attr="disabled" wire:target="sendInvite"><x-bs-admin::icon name="ri-mail-send" class="size-4" />{{ __('staff.invite_send') }}</x-bs-admin::button>
            </x-slot:footer>
        </x-bs-admin::modal>

        <x-bs-admin::confirm-dialog model="removeOpen" :title="$targetEmail === '' ? __('staff.remove_title', ['name' => $targetName]) : __('staff.revoke_title', ['email' => $targetEmail])" icon="ri-user-unfollow" danger ok-icon="ri-user-unfollow"
            :ok="__($targetEmail === '' ? 'staff.remove_ok' : 'staff.revoke_ok')" confirm="remove" cancel="cancelRemove">
            <p class="m-0 [overflow-wrap:anywhere]">{{ $targetEmail === '' ? __('staff.remove_text', ['name' => $targetName]) : __('staff.revoke_text', ['email' => $targetEmail]) }}</p>
        </x-bs-admin::confirm-dialog>
    @endif

    <x-bs-admin::toast :message="$toast" :tone="$toastTone" dismiss="dismissToast" :undo="$undoTarget !== '' ? 'undoGroup' : null" :seq="$toastSeq" />
</div>
