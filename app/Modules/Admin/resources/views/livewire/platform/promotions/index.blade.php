@php
    use App\Modules\Admin\Livewire\Platform\Promotions\Index;
    use App\Modules\Admin\Support\Promotions\PromotionText;
    use App\Modules\Billing\Support\PromotionDesk;
    use App\Modules\Billing\Support\PromotionNeed;

    // board «Chương trình và mã khuyến mại» 1a–1d
    $card = 'min-w-0 rounded-md border border-border bg-surface shadow-card';
    $limits = ['percent' => PromotionText::percent(PromotionNeed::approvalOverBp()), 'budget' => PromotionText::money(PromotionNeed::approvalOverBudgetVnd())];
    $tabs = array_map(fn (string $t): array => ['key' => $t, 'label' => PromotionText::say('tab_'.$t), 'count' => $counts[$t]], Index::TABS);
    $href = fn (array $row): string => route($row['state'] === PromotionDesk::DRAFT ? 'platform.promotions.edit' : 'platform.promotions.show', ['promotion' => $row['ulid']]);
    $offers = function (array $row) use ($items): string {
        $lines = PromotionText::benefits(array_slice($row['benefits'], 0, 2), $items);
        $more = count($row['benefits']) - count($lines);

        return implode('; ', $more > 0 ? [...$lines, PromotionText::say('more_benefits', ['n' => $more])] : $lines);
    };
    $busy = 'setTab,search,nextPage,previousPage,clearSearch,$refresh';
@endphp
<div class="flex flex-col gap-4">
    @if (! $may)
        <x-bs-admin::alert color="warning" icon="ri-lock" role="note">{{ __('admin.promo_noperm') }}</x-bs-admin::alert>
    @else
        <x-bs-admin::screen-head :title="__('admin.platform_promotions')" :crumb="[['label' => __('admin.platform_promotions')]]"
            :desc="__('admin.promo_desc', $limits)" :guide="false">
            <x-bs-admin::button color="primary" class="shrink-0" :href="route('platform.promotions.create')">
                <x-bs-admin::icon name="ri-add" class="size-[1.15em] shrink-0" /><span>{{ __('admin.promo_create') }}</span>
            </x-bs-admin::button>
        </x-bs-admin::screen-head>

        @if ($counts['all'] > 0 || $failed)
            <x-bs-admin::count-tabs :tabs="$tabs" :active="$tab" action="setTab" :label="__('admin.promo_tabs')" panel="km-panel" ids="km-tab" />
        @endif

        <section id="km-panel" class="{{ $card }} @container/km" @if ($counts['all'] > 0 || $failed) role="tabpanel" aria-labelledby="km-tab-{{ $tab }}" @else aria-labelledby="km-list-h" @endif>
            <div class="border-b border-border px-4 py-3">
                <h2 id="km-list-h" class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold leading-snug text-text-strong">{{ __('admin.promo_list') }}</h2>
            </div>
            <div class="flex flex-col gap-3 p-4">
                @if ($counts['all'] > 0 || $failed)
                    <x-bs-admin::search :label="__('admin.promo_search')" maxlength="{{ Index::SEARCH_MAX }}" wire:model.live.debounce.300ms="search" />
                @endif

                <div wire:loading.delay.flex wire:target="{{ $busy }}" class="flex-col gap-2.5">
                    <div class="h-4 w-[70%] animate-pulse rounded bg-surface-muted" aria-hidden="true"></div>
                    <div class="h-4 w-[55%] animate-pulse rounded bg-surface-muted" aria-hidden="true"></div>
                    <p class="sr-only">{{ __('admin.promo_loading') }}</p>
                </div>

                <div wire:loading.remove.delay wire:target="{{ $busy }}" class="flex flex-col gap-3">
                    @if ($failed)
                        <x-bs-admin::alert color="danger">
                            {{ __('admin.promo_failed') }}
                            <x-bs-admin::button variant="ghost" color="danger" size="sm" class="underline" wire:click="$refresh">{{ __('admin.promo_retry') }}</x-bs-admin::button>
                        </x-bs-admin::alert>
                    @elseif ($counts['all'] === 0)
                        <div class="flex flex-col items-center gap-2 px-4 py-10 text-center text-body text-text-muted">
                            <x-bs-admin::icon name="ri-coupon-3" class="size-8" />
                            <b class="text-text-strong">{{ __('admin.promo_empty') }}</b>
                            <span>{{ __('admin.promo_empty_text') }}</span>
                            <x-bs-admin::button color="primary" :href="route('platform.promotions.create')">
                                <x-bs-admin::icon name="ri-add" class="size-[1.15em] shrink-0" /><span>{{ __('admin.promo_create_first') }}</span>
                            </x-bs-admin::button>
                        </div>
                    @elseif ($rows === [])
                        <div class="flex flex-col items-center gap-2 px-4 py-10 text-center text-body text-text-muted">
                            <span>{{ __('admin.promo_nomatch') }}</span>
                            @if (trim($search) !== '')
                                <x-bs-admin::button variant="outline" color="secondary" wire:click="clearSearch">{{ __('admin.promo_clear_search') }}</x-bs-admin::button>
                            @endif
                        </div>
                    @else
                        <table class="hidden w-full border-collapse text-body @min-[52rem]/km:table [&_td]:border-b [&_td]:border-border [&_td]:p-3 [&_td]:align-top [&_th]:border-b [&_th]:border-border [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-start [&_th]:text-caption [&_th]:font-semibold [&_th]:text-text-muted">
                            <thead>
                                <tr>
                                    @foreach (['name', 'offer', 'uses', 'budget', 'period', 'state'] as $col)
                                        <th scope="col">{{ __('admin.promo_col_'.$col) }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr wire:key="km-r-{{ $row['ulid'] }}">
                                        <td>
                                            <a href="{{ $href($row) }}" wire:navigate class="block font-semibold text-text-strong [overflow-wrap:anywhere] hover:underline">{{ $row['name'] }}</a>
                                            <span class="font-mono">{{ $row['code'] }}</span>
                                        </td>
                                        <td class="[overflow-wrap:anywhere]">{{ $offers($row) }}</td>
                                        @foreach ([[PromotionText::uses($row), PromotionText::share($row['used_count'], $row['max_uses'])], [PromotionText::budget($row), PromotionText::share($row['used_vnd'], $row['budget_vnd'])]] as [$words, $share])
                                            <td class="tabular-nums">
                                                {{ $words }}
                                                <span class="mt-1.5 flex h-1.5 overflow-hidden rounded-full bg-track" aria-hidden="true"><span class="block h-1.5 rounded-full bg-primary-text" style="width: {{ $share }}%"></span></span>
                                            </td>
                                        @endforeach
                                        <td class="tabular-nums">{{ PromotionText::period($row) }}</td>
                                        <td><x-bs-admin::badge :soft="true" :color="PromotionText::tone($row['state'])">{{ PromotionText::state($row['state']) }}</x-bs-admin::badge></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>

                        <ul class="m-0 flex list-none flex-col gap-3 p-0 @min-[52rem]/km:hidden">
                            @foreach ($rows as $row)
                                <li wire:key="km-c-{{ $row['ulid'] }}" class="flex flex-col gap-2 rounded-md border border-border bg-surface p-3.5 text-body">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <a href="{{ $href($row) }}" wire:navigate class="block font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $row['name'] }}</a>
                                            <span class="font-mono">{{ $row['code'] }}</span>
                                        </div>
                                        <x-bs-admin::badge :soft="true" :color="PromotionText::tone($row['state'])" class="shrink-0">{{ PromotionText::state($row['state']) }}</x-bs-admin::badge>
                                    </div>
                                    <span class="[overflow-wrap:anywhere]">{{ $offers($row) }}</span>
                                    <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-caption [&_dd]:m-0 [&_dt]:text-text-muted">
                                        <dt>{{ __('admin.promo_col_uses') }}</dt><dd>{{ PromotionText::uses($row) }}</dd>
                                        <dt>{{ __('admin.promo_col_budget') }}</dt><dd>{{ PromotionText::budget($row) }}</dd>
                                        <dt>{{ __('admin.promo_col_period') }}</dt><dd>{{ PromotionText::period($row) }}</dd>
                                    </dl>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @include('admin::livewire.platform.promotions.partials.pager', ['back' => $trail !== [], 'forward' => $next !== null, 'previous' => 'previousPage', 'following' => 'nextPage'])
                </div>
            </div>
        </section>
    @endif

    <x-bs-admin::toast :message="$toast" :seq="$toastSeq" dismiss="dismissToast" />
</div>
