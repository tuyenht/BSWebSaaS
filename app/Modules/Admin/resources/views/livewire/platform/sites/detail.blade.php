@php
    use App\Modules\Admin\Livewire\Platform\Sites\Detail;
    use App\Modules\Admin\Support\Sites\SiteDirectory;
    use Illuminate\Support\Js;

    $customer = $site->tenant;
    $created = $siteTime->forDisplay($site->created_at)?->locale(app()->getLocale())->isoFormat('L') ?? '—';
    $planName = $plan === null ? __('admin.customers_no_plan') : ($plan->is_active ? $plan->name : __('admin.customers_plan_legacy', ['plan' => $plan->name]));
    $domainState = SiteDirectory::domainState($site);
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $cardHead = 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3';
    $h2 = 'm-0 flex-auto text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong';
    $dl = 'm-0 grid grid-cols-1 gap-x-4 gap-y-1 p-4 text-body @min-[30rem]/ws:grid-cols-[minmax(0,9.375rem)_minmax(0,1fr)] @min-[30rem]/ws:gap-y-2';
    $dd = 'm-0 mb-2 text-text-strong [overflow-wrap:anywhere] last:mb-0 @min-[30rem]/ws:mb-0';
    $why = 'm-0 flex items-start gap-1.5 text-small text-text-muted';
    $tabs = array_map(fn (string $key): array => ['key' => $key, 'label' => __('admin.psites.tab_'.str_replace('-', '_', $key))], Detail::TABS);
@endphp
{{-- wfDirty: the unsaved changes of the embedded «Quy trình duyệt» tab, which keep the member on it (board 04) --}}
<div class="@container/ws flex flex-col gap-4" x-data="{ wfDirty: 0 }" x-on:wf-dirty="wfDirty = $event.detail.n">
    <div>
        <a href="{{ route('platform.sites.index') }}" wire:navigate
           class="inline-flex min-h-hit items-center gap-1 rounded pe-2 text-body font-medium text-primary-text hover:underline">
            <x-bs-admin::icon name="ri-arrow-left-s" class="size-5" />{{ __('admin.psites.back') }}
        </a>
    </div>

    @if ($roleStrip !== null)
        <p role="note" class="m-0 flex items-start gap-2 rounded border border-border bg-surface-muted px-3.5 py-2.5 text-body text-text [overflow-wrap:anywhere]">
            <x-bs-admin::icon name="ri-shield-user" class="mt-0.5 size-5 shrink-0 text-text-muted" />
            <span>{{ $roleStrip }}</span>
        </p>
    @endif

    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
        <div class="min-w-0 flex-[1_1_20rem]">
            <h1 id="ws-title" tabindex="-1" class="m-0 text-[calc(1.25rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong [overflow-wrap:anywhere]">{{ $site->name }}</h1>
            <div class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1.5">
                <x-bs-admin::status-pill :status="$site->status">{{ __('admin.psites.status_'.$site->status) }}</x-bs-admin::status-pill>
                <span class="text-small text-text-muted [overflow-wrap:anywhere]">{{ $host ?? __('admin.no_domain') }}</span>
            </div>
        </div>
        <div class="flex min-w-0 max-w-full flex-wrap items-start gap-2">
            @if ($served !== null)
                <x-bs-admin::button variant="outline" color="primary" :href="'https://'.$served" :navigate="false" target="_blank" rel="noopener"
                    :aria-label="__('admin.psites.open_site_aria', ['name' => $site->name])">
                    <x-bs-admin::icon name="ri-external-link" class="size-4" />{{ __('admin.psites.open_site') }}
                </x-bs-admin::button>
            @endif
            @if ($canImpersonate)
                <x-bs-admin::button variant="outline" color="primary" data-sup-btn
                    x-on:click="$dispatch('open-support-start', { ulid: {{ Js::from($site->ulid) }} })">
                    <x-bs-admin::icon name="ri-user-shared" class="size-4" />{{ __('admin.support.start_title') }}
                </x-bs-admin::button>
            @endif
            @if (($canOpenCustomers && $customer !== null) || $site->status !== 'archived')
                <x-bs-admin::list.actions head :name="$site->name" :label="__('admin.psites.more_for', ['name' => $site->name])" :title="__('admin.psites.row_menu_title', ['name' => $site->name])">
                    <x-slot:menu>
                        <p class="list-mh m-0" aria-hidden="true">{{ __('admin.psites.row_menu_title', ['name' => $site->name]) }}</p>
                        @if ($canOpenCustomers && $customer !== null)
                            <x-bs-admin::list.menu-item icon="ri-building-2" :href="route('platform.tenants.show', $customer->ulid)" wire:navigate>{{ __('admin.psites.view_customer') }}</x-bs-admin::list.menu-item>
                        @endif
                        @if ($site->status !== 'archived')
                            @if ($canOpenCustomers && $customer !== null)<x-bs-admin::list.menu-sep />@endif
                            @include('admin::livewire.platform.sites.partials.status-items', ['lock' => $manageLock])
                        @endif
                    </x-slot:menu>
                </x-bs-admin::list.actions>
            @endif
        </div>
    </div>

    @if ($site->status === 'suspended')
        <div class="flex flex-col gap-2">
            <x-bs-admin::alert color="warning" icon="ri-pause-circle" role="status">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <span class="min-w-0 flex-[1_1_16.25rem] [overflow-wrap:anywhere]">{{ $suspendReason === null ? __('admin.psites.suspended_alert') : __('admin.psites.suspended_alert_why', ['why' => $suspendReason]) }}</span>
                    @if ($manageLock !== null)
                        <x-bs-admin::button size="sm" variant="outline" color="primary" aria-disabled="true" aria-describedby="ws-manage-lock">
                            <x-bs-admin::icon name="ri-play-circle" class="size-4" />{{ __('admin.psites.reopen') }}
                        </x-bs-admin::button>
                    @else
                        <x-bs-admin::button size="sm" variant="outline" color="primary"
                            x-on:click="$dispatch('open-site-status', { mode: 'resume', ulids: [{{ Js::from($site->ulid) }}] })">
                            <x-bs-admin::icon name="ri-play-circle" class="size-4" />{{ __('admin.psites.reopen') }}
                        </x-bs-admin::button>
                    @endif
                </div>
            </x-bs-admin::alert>
            @if ($manageLock !== null)
                <p id="ws-manage-lock" class="{{ $why }}"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" /><span>{{ $manageLock }}</span></p>
            @endif
        </div>
    @elseif ($site->status === 'paused')
        @php
            // since when and why as its pause recorded them: «nobody opened it» only when that was the reason, and
            // the last visit only when it is known to be one
            $day = fn ($at): ?string => $siteTime->forDisplay($at)?->locale(app()->getLocale())->isoFormat('L');
            $seen = $lastVisit === null ? null : $day($lastVisit);
            $pausedLine = match (true) {
                $pause === null => __('admin.psites.paused_alert'),
                $pause->idleDays === null => __('admin.psites.paused_alert_since', ['date' => $day($pause->at)]),
                $seen === null => __('admin.psites.paused_alert_idle', ['date' => $day($pause->at), 'days' => $pause->idleDays]),
                default => __('admin.psites.paused_alert_idle_seen', ['date' => $day($pause->at), 'days' => $pause->idleDays, 'seen' => $seen]),
            };
        @endphp
        <div class="flex flex-col gap-2">
            <x-bs-admin::alert color="info" icon="ri-zzz" role="status">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    {{-- the part between [[ and ]] is the board's bold words --}}
                    <span class="min-w-0 flex-[1_1_16.25rem] [overflow-wrap:anywhere]">{!! str_replace(['[[', ']]'], ['<b class="font-semibold">', '</b>'], e($pausedLine)) !!} {{ __('admin.psites.paused_alert_next') }}</span>
                    @if ($manageLock !== null)
                        <x-bs-admin::button size="sm" variant="outline" color="primary" aria-disabled="true" aria-describedby="ws-manage-lock">
                            <x-bs-admin::icon name="ri-play-circle" class="size-4" />{{ __('admin.psites.reopen') }}
                        </x-bs-admin::button>
                    @else
                        <x-bs-admin::button size="sm" variant="outline" color="primary"
                            x-on:click="$dispatch('open-site-reopen', { ulid: {{ Js::from($site->ulid) }} })">
                            <x-bs-admin::icon name="ri-play-circle" class="size-4" />{{ __('admin.psites.reopen') }}
                        </x-bs-admin::button>
                    @endif
                </div>
            </x-bs-admin::alert>
            @if ($manageLock !== null)
                <p id="ws-manage-lock" class="{{ $why }}"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" /><span>{{ $manageLock }}</span></p>
            @endif
        </div>
    @endif

    {{-- A refused switch puts focus back on the open tab: the arrow keys (count-tabs) move focus before they click --}}
    {{-- The tabs wrap instead of scrolling (board 04 .wn-tabs); in a column of 340px or less each tab takes its own row --}}
    <x-bs-admin::count-tabs :tabs="$tabs" :active="$tab" model="tab" :label="__('admin.psites.tabs_label')" panel="ws-panel"
        class="@max-[21.25rem]/ws:*:flex-[1_1_100%]"
        x-on:click.capture="const t = $event.target.closest('[role=tab]'); if (wfDirty > 0 && t && t.getAttribute('aria-selected') !== 'true') { $event.preventDefault(); $event.stopPropagation(); $el.querySelector('[role=tab][aria-selected=true]')?.focus(); $dispatch('bs-toast', { text: {{ Js::from(__('admin.psites.wf_tab_blocked')) }} }) }" />

    <div id="ws-panel" role="tabpanel" aria-labelledby="ws-panel-tab-{{ $tab }}" tabindex="-1" class="min-w-0">
        @if ($tab === 'tong-quan')
            <div class="grid grid-cols-1 gap-4 @min-[56.25rem]/ws:grid-cols-2">
                <section class="{{ $card }}" aria-labelledby="ws-s1">
                    <div class="{{ $cardHead }}"><h2 id="ws-s1" class="{{ $h2 }}">{{ __('admin.psites.info_title') }}</h2></div>
                    <dl class="{{ $dl }}">
                        <dt class="text-text-muted">{{ __('admin.psites.info_name') }}</dt>
                        <dd class="{{ $dd }}">{{ $site->name }}</dd>
                        <dt class="text-text-muted">{{ __('admin.psites.info_address') }}</dt>
                        <dd class="{{ $dd }}">{{ $host ?? __('admin.no_domain') }}</dd>
                        <dt class="text-text-muted">{{ __('admin.psites.info_code') }}</dt>
                        <dd class="{{ $dd }}">{{ $site->code }}</dd>
                        <dt class="text-text-muted">{{ __('admin.psites.col_type') }}</dt>
                        <dd class="{{ $dd }}">{{ $typeName ?? '—' }}</dd>
                        <dt class="text-text-muted">{{ __('admin.psites.col_created') }}</dt>
                        <dd class="{{ $dd }}">{{ $created }}</dd>
                    </dl>
                </section>

                <section class="{{ $card }}" aria-labelledby="ws-s2">
                    <div class="{{ $cardHead }}"><h2 id="ws-s2" class="{{ $h2 }}">{{ __('admin.psites.customer_title') }}</h2></div>
                    <dl class="{{ $dl }}">
                        <dt class="text-text-muted">{{ __('admin.psites.info_customer') }}</dt>
                        <dd class="{{ $dd }}">
                            @if ($customer === null)
                                —
                            @elseif ($canOpenCustomers)
                                {{-- hit-sized, pulled back into the line so it sits on the label's baseline (board 04 «Khách hàng & gói») --}}
                                <a href="{{ route('platform.tenants.show', $customer->ulid) }}" wire:navigate class="-my-[calc((var(--spacing-hit)-1lh)/2)] inline-flex min-h-hit items-center font-semibold text-primary-text hover:underline">{{ $customer->name }}</a>
                            @else
                                {{ $customer->name }}
                            @endif
                        </dd>
                        <dt class="text-text-muted">{{ __('admin.psites.info_plan') }}</dt>
                        <dd class="{{ $dd }}">@if ($plan === null){{ $planName }}@else{{ __('admin.psites.plan_of_customer', ['customer' => $customer?->name ?? '—']) }} <b class="font-semibold">{{ $planName }}</b>@endif</dd>
                    </dl>
                    <div class="flex flex-col items-start gap-3 px-4 pb-4">
                        <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /><span>{{ __('admin.psites.plan_note') }}</span></p>
                        @if ($canOpenCustomers && $customer !== null)
                            <x-bs-admin::button variant="outline" color="primary" :href="route('platform.tenants.show', $customer->ulid)">
                                <x-bs-admin::icon name="ri-exchange" class="size-4" />{{ __('admin.psites.change_plan_at_customer') }}
                            </x-bs-admin::button>
                        @endif
                    </div>
                </section>

                @if ($connections !== null)
                    <section class="{{ $card }}" aria-labelledby="ws-s3">
                        <div class="{{ $cardHead }}"><h2 id="ws-s3" class="{{ $h2 }}">{{ __('admin.psites.mc_title') }}</h2></div>
                        <div class="flex flex-col items-start gap-3 p-4">
                            @if ($connections === false)
                                <p class="m-0 text-small text-text-muted">{{ __('admin.psites.mc_count_failed') }}</p>
                            @else
                                <p class="m-0 text-body font-semibold text-text-strong">{{ $connections === 0 ? __('admin.psites.mc_none') : trans_choice('admin.psites.mc_count', $connections) }}</p>
                            @endif
                            <p class="{{ $why }}"><x-bs-admin::icon name="ri-information" class="mt-0.5 size-4 shrink-0" /><span>{{ __('admin.psites.mc_note') }}</span></p>
                            {{-- after a failed count it counts again too, while the dialog reads its list --}}
                            <x-bs-admin::button variant="outline" color="primary" aria-haspopup="dialog"
                                x-on:click="$dispatch('open-site-connections'){{ $connections === false ? '; $wire.$refresh()' : '' }}">
                                <x-bs-admin::icon name="ri-plug" class="size-4" />{{ __('admin.psites.mc_open') }}
                            </x-bs-admin::button>
                        </div>
                    </section>
                @endif
            </div>
        @elseif ($tab === 'tinh-nang')
            @livewire(\App\Modules\Admin\Livewire\Platform\Sites\Features::class, ['ulid' => $site->ulid], key('ws-features-'.$site->ulid))
        @elseif ($tab === 'quy-trinh')
            @livewire(\App\Modules\Admin\Livewire\WorkflowSettings::class, ['ulid' => $site->ulid, 'embedded' => true], key('ws-workflow-'.$site->ulid))
        @else
            <div class="flex flex-col gap-3.5">
                @if (($domainState['state'] ?? null) === 'ip')
                    <x-bs-admin::alert color="warning" icon="ri-error-warning" role="status">{{ __('admin.psites.ip_alert', ['host' => $host ?? $site->name]) }}</x-bs-admin::alert>
                @endif
                @livewire(\App\Modules\Admin\Livewire\Settings\Domains::class, ['ulid' => $site->ulid, 'embedded' => true], key('ws-domains-'.$site->ulid))
            </div>
        @endif
    </div>
    @if ($canImpersonate)
        <livewire:admin.platform.support.start-dialog />
    @endif
    {{-- there whatever the status, so the dialog that just changed the website closes in its own time and its message stays --}}
    @if ($canManage)
        <livewire:admin.platform.sites.reopen-dialog />
        <livewire:admin.platform.sites.status-dialog />
    @endif
    @if ($connections !== null)
        <livewire:admin.platform.sites.connections-dialog :ulid="$site->ulid" :name="$site->name" :key="'ws-connections-'.$site->ulid" />
    @endif
</div>
