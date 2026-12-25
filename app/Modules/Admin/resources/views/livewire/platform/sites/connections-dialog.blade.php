@php
    $why = 'm-0 flex items-start gap-1.5 text-small text-text-muted';
    $rowLine = 'flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border px-3.5 py-3 last:border-b-0';
@endphp
{{-- The website's page opens it with $dispatch('open-site-connections'). It shows at once, on its loading face,
     and reads the list then. While it stops a connection it does not close, so its answer is always seen. --}}
<div x-data x-on:open-site-connections.window="$wire.isOpen = true; $wire.open()">
    <x-bs-admin::modal model="isOpen" size="form" dismiss="dismissed" :describedby="$asked === null ? null : 'ws-mc-ask'"
        wire:loading.attr="aria-busy" wire:target="stop"
        :title="$asked === null ? __('admin.psites.mc_title') : __('admin.psites.mc_ask_title')"
        :subtitle="__('admin.psites.mc_site', ['name' => $siteName])" :close-label="__('admin.psites.mc_close')">
        @if ($asked === null)
            <div wire:key="ws-mc-loading" wire:loading.class.remove="hidden" wire:target="open" @class(['rounded border border-border', 'hidden' => $list !== 'loading'])>
                <x-bs-admin::sr-live>{{ __('admin.psites.mc_loading') }}</x-bs-admin::sr-live>
                @for ($i = 0; $i < 3; $i++)
                    <div class="{{ $rowLine }}"><x-bs-admin::skeleton class="h-3.5 w-[70%]" /></div>
                @endfor
            </div>

            <div wire:key="ws-mc-list" wire:loading.class="hidden" wire:target="open" class="flex flex-col gap-3.5">
                @if ($list === 'failed')
                    <x-bs-admin::alert color="danger" icon="ri-close-circle">{{ __('admin.psites.mc_list_failed') }}</x-bs-admin::alert>
                    <div>
                        <x-bs-admin::button variant="outline" color="secondary" wire:click="open">
                            <x-bs-admin::icon name="ri-refresh" class="size-4" />{{ __('admin.list.retry') }}
                        </x-bs-admin::button>
                    </div>
                @elseif ($list === 'ready' && $rows === [])
                    <div class="px-4 py-6 text-center">
                        <p class="m-0 text-body font-semibold text-text-strong">{{ __('admin.psites.mc_empty') }}</p>
                        <p class="m-0 mt-1 text-small text-text-muted">{{ __('admin.psites.mc_empty_text') }}</p>
                    </div>
                @elseif ($list === 'ready')
                    <ul class="m-0 list-none rounded border border-border p-0" aria-label="{{ __('admin.psites.mc_title') }}">
                        @foreach ($rows as $row)
                            <li wire:key="ws-mc-{{ $row['ulid'] }}" id="ws-mc-{{ $row['ulid'] }}" tabindex="-1" class="{{ $rowLine }}">
                                <div class="min-w-0 flex-[1_1_13.75rem] [overflow-wrap:anywhere]">
                                    <div class="text-body font-medium text-text-strong">
                                        <bdi>{{ $row['app'] }}</bdi>
                                        @if (! $row['open'])
                                            <x-bs-admin::badge color="secondary" soft><x-bs-admin::icon name="ri-forbid" class="size-3.5 shrink-0" />{{ __('admin.psites.mc_stopped') }}</x-bs-admin::badge>
                                        @elseif (! $row['works'])
                                            <x-bs-admin::badge color="secondary" soft><x-bs-admin::icon name="ri-time" class="size-3.5 shrink-0" />{{ __('admin.psites.mc_expired') }}</x-bs-admin::badge>
                                        @endif
                                    </div>
                                    <div class="mt-0.5 text-small text-text-muted">{{ __('admin.psites.mc_made', ['who' => $row['who'], 'at' => $row['made']]) }}</div>
                                    <div class="mt-0.5 text-small text-text-muted">{{ __('admin.psites.mc_scopes', ['scopes' => $row['scopes']]) }}</div>
                                    <div class="mt-0.5 text-small text-text-muted">{{ $row['last'] }}</div>
                                </div>
                                @if ($row['open'])
                                    @if ($lock === null)
                                        <x-bs-admin::button id="ws-mc-stop-{{ $row['ulid'] }}" size="sm" variant="outline" color="secondary" wire:click="ask('{{ $row['ulid'] }}')"
                                            :aria-label="__('admin.psites.mc_stop_aria', ['who' => $row['who']])">
                                            <x-bs-admin::icon name="ri-link-unlink" class="size-4" />{{ __('admin.psites.mc_stop') }}
                                        </x-bs-admin::button>
                                    @else
                                        <x-bs-admin::button size="sm" variant="outline" color="secondary" aria-disabled="true" aria-describedby="ws-mc-lock"
                                            :aria-label="__('admin.psites.mc_stop_aria', ['who' => $row['who']])">
                                            <x-bs-admin::icon name="ri-lock" class="size-4" />{{ __('admin.psites.mc_stop') }}
                                        </x-bs-admin::button>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($total > count($rows))
                        <p class="m-0 text-small text-text-muted">{{ __('admin.psites.mc_more', ['shown' => count($rows), 'n' => $total]) }}</p>
                    @endif
                @endif
            </div>
            @if ($lock !== null)
                <p id="ws-mc-lock" class="{{ $why }}"><x-bs-admin::icon name="ri-lock" class="mt-0.5 size-4 shrink-0" /><span>{{ $lock }} {{ __('admin.psites.mc_lock_look') }}</span></p>
            @endif
        @else
            {{-- the names are put in after the sentence is escaped, each escaped by itself: the application chose its own --}}
            <p id="ws-mc-ask" class="m-0 text-body text-text [overflow-wrap:anywhere]">{!! strtr(e(__('admin.psites.mc_ask')), [':app' => '<b class="font-semibold"><bdi>'.e($asked['app']).'</bdi></b>', ':who' => e($asked['who'])]) !!}</p>
            <x-bs-admin::alert color="warning" icon="ri-error-warning">{{ __('admin.psites.mc_ask_warning') }}</x-bs-admin::alert>
            @if ($failed)
                <x-bs-admin::alert color="danger" icon="ri-close-circle">{{ __('admin.psites.mc_stop_failed') }}</x-bs-admin::alert>
            @endif
        @endif

        <x-slot:footer>
            @if ($asked === null)
                <x-bs-admin::button wire:key="ws-mc-close" id="ws-mc-close" variant="outline" color="secondary" autofocus x-on:click="hide()">{{ __('admin.close') }}</x-bs-admin::button>
            @else
                {{-- the way out takes the focus first --}}
                <x-bs-admin::button wire:key="ws-mc-back" id="ws-mc-back" variant="outline" color="secondary" wire:click="back" wire:loading.attr="disabled" wire:target="stop">{{ __('admin.cancel') }}</x-bs-admin::button>
                <x-bs-admin::button wire:key="ws-mc-ok" id="ws-mc-ok" color="danger" wire:click="stop" wire:loading.attr="disabled" wire:target="stop">
                    <x-bs-admin::icon name="ri-link-unlink" class="size-4" wire:loading.remove wire:target="stop" />
                    <x-bs-admin::icon name="ri-loader-4" class="size-4 animate-spin motion-reduce:animate-none" wire:loading wire:target="stop" />
                    <span wire:loading.remove wire:target="stop">{{ $failed ? __('admin.psites.mc_stop_again') : __('admin.psites.mc_stop') }}</span>
                    <span wire:loading wire:target="stop">{{ __('admin.psites.mc_stopping') }}</span>
                </x-bs-admin::button>
            @endif
        </x-slot:footer>
    </x-bs-admin::modal>
</div>
