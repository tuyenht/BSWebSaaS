{{-- «Vị trí đặt» (board 28): the places where the whole website shows shared blocks, one language at a
     time, in two groups; each row names its blocks and how many categories place their own there. --}}
@php
    use App\Modules\Admin\Livewire\Blocks\Places;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $num = fn (int $n): string => Number::format($n, locale: app()->getLocale());
    $regionIcon = ['footer' => 'ri-layout-bottom', 'header' => 'ri-layout-top', 'sidebar' => 'ri-layout-right', 'inline' => 'ri-insert-column-right', 'menu' => 'ri-node-tree'];
    $groupIcon = ['list' => 'ri-file-list-3', 'product' => 'ri-shopping-bag-3'];
    $categoriesUrl = Gate::allows('taxonomies.manage') ? route('admin.taxonomies.index') : null;
@endphp
<div class="flex min-w-0 flex-col gap-3.5">
    <div class="flex flex-wrap items-center gap-x-3.5 gap-y-2.5">
        <p class="m-0 min-w-0 flex-[1_1_18rem] text-body leading-relaxed text-text">{{ __('blocks.places.intro') }}</p>
        @if (count($locales) > 1)
            <div role="group" aria-label="{{ __('blocks.places.lang_label') }}" class="inline-flex flex-wrap gap-1 rounded-md border border-border bg-surface p-1">
                @foreach ($locales as $locale)
                    <button type="button" wire:click="$set('lang', {{ Js::from($locale) }})" aria-pressed="{{ $lang === $locale ? 'true' : 'false' }}" wire:key="pl-lang-{{ $locale }}"
                        @class([
                            'hit-area inline-flex min-h-control-row min-w-control-row items-center justify-center rounded px-3 text-small font-semibold',
                            'bg-primary-soft text-primary-text' => $lang === $locale,
                            'text-text-muted hover:text-text-strong' => $lang !== $locale,
                        ])>{{ strtoupper($locale) }}</button>
                @endforeach
            </div>
        @endif
    </div>

    <div wire:loading.delay wire:target="lang"><x-bs-admin::skeleton /></div>

    @if ($failed)
        <x-bs-admin::alert color="danger" role="alert" data-state="error">
            <div class="flex flex-wrap items-center gap-3">
                <span class="min-w-0 flex-[1_1_14rem]"><b>{{ __('blocks.places.error_title') }}</b> {{ __('blocks.places.error_text') }}</span>
                <x-bs-admin::button variant="outline" color="secondary" wire:click="$refresh">
                    <x-bs-admin::icon name="ri-refresh" class="size-4" /> {{ __('blocks.retry') }}
                </x-bs-admin::button>
            </div>
        </x-bs-admin::alert>
    @elseif (! $anyBlock)
        <x-bs-admin::card flush data-state="empty" class="flex min-w-0 flex-col items-center gap-3 px-5 py-10 text-center">
            <span class="inline-flex size-15 items-center justify-center rounded-full bg-bg text-text-muted" aria-hidden="true">
                <x-bs-admin::icon name="ri-layout-masonry" class="size-7" />
            </span>
            <h2 class="m-0 text-[calc(1rem+var(--user-text-boost))] font-semibold text-text-strong">{{ __('blocks.places.empty_title') }}</h2>
            <p class="m-0 max-w-[30rem] text-small text-text-muted">{{ __('blocks.places.empty_text') }}</p>
            <x-bs-admin::button color="primary" wire:click="$parent.openAdd" aria-haspopup="dialog">
                <x-bs-admin::icon name="ri-add" class="size-4" /> {{ __('blocks.add') }}
            </x-bs-admin::button>
        </x-bs-admin::card>
    @else
        <div wire:loading.delay.class="hidden" wire:target="lang" class="flex min-w-0 flex-col gap-3.5">
            @foreach (Places::GROUPS as $group => $slots)
                <x-bs-admin::card flush class="min-w-0 overflow-hidden" wire:key="pl-group-{{ $group }}">
                    <h2 class="m-0 flex items-center gap-2 border-b border-border bg-surface-muted px-4 py-3 text-body font-bold text-text-strong">
                        <x-bs-admin::icon :name="$groupIcon[$group]" class="size-4 shrink-0 text-text-muted" />{{ __('blocks.places.group_'.$group) }}
                    </h2>
                    @foreach ($slots as $slot)
                        @php
                            $row = $rows[$slot];
                            $name = __('blocks.slot.'.$slot);
                            $pick = $row['blocks'] === [] ? __('blocks.places.choose') : __('blocks.places.change');
                        @endphp
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5 border-b border-border px-4 py-3.5 last:border-b-0" data-slot-row="{{ $slot }}" wire:key="pl-{{ $slot }}">
                            <div class="min-w-0 flex-[1_1_15rem]">
                                <h3 class="m-0 text-body font-semibold text-text-strong">{{ $name }}</h3>
                                <p class="m-0 text-small text-text-muted">{{ __('blocks.where.'.$slot) }}</p>
                            </div>
                            <div class="flex min-w-0 flex-[2_1_16rem] flex-col gap-1.5">
                                @if ($row['blocks'] !== [])
                                    <ul class="m-0 flex list-none flex-wrap gap-1.5 p-0">
                                        @foreach ($row['blocks'] as $block)
                                            <li class="inline-flex max-w-full items-center gap-1.5 rounded-full border border-border bg-surface-muted px-2.5 py-1 text-small font-semibold text-text [overflow-wrap:anywhere]">
                                                <x-bs-admin::icon :name="$block['name'] === null ? 'ri-delete-bin-6' : ($regionIcon[$block['region']] ?? 'ri-stack')" class="size-4 shrink-0" />
                                                {{ $block['name'] ?? __('blocks.places.gone') }}
                                                @if ($block['name'] === null)
                                                    <span class="text-warning-text">· {{ __('blocks.places.gone_note') }}</span>
                                                @elseif (! $block['published'])
                                                    <span class="text-warning-text">· {{ __('blocks.places.draft_note') }}</span>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <p class="m-0 text-small text-text-muted">{{ __('blocks.places.'.$row['empty'], ['lang' => strtoupper($mainLocale)]) }}</p>
                                @endif
                                @if ($row['overrides'] !== null)
                                    <p class="m-0 text-small text-text-muted">
                                        @if ($row['overrides'] === 0)
                                            {{ __('blocks.places.no_overrides') }}
                                        @elseif ($categoriesUrl !== null)
                                            <a href="{{ $categoriesUrl }}" wire:navigate class="hit-area inline-flex font-semibold text-primary-text underline underline-offset-2">{{ trans_choice('blocks.places.overrides', $row['overrides'], ['n' => $num($row['overrides'])]) }}</a>
                                        @else
                                            {{ trans_choice('blocks.places.overrides', $row['overrides'], ['n' => $num($row['overrides'])]) }}
                                        @endif
                                    </p>
                                @endif
                            </div>
                            <div class="ms-auto flex-none">
                                @if ($row['overrides'] !== null)
                                    <x-bs-admin::button variant="outline" color="primary" wire:click="openPick({{ Js::from($slot) }})" aria-haspopup="dialog"
                                        :aria-label="__('blocks.places.pick_aria', ['action' => $pick, 'name' => $name, 'lang' => strtoupper($lang)])">
                                        <x-bs-admin::icon name="ri-edit-2" class="size-4" /> {{ $pick }}
                                    </x-bs-admin::button>
                                @else
                                    <span class="inline-flex max-w-[16rem] items-center gap-1.5 text-small text-text-muted">
                                        <x-bs-admin::icon name="ri-lock" class="size-4 shrink-0" />{{ __('blocks.places.locked', ['max' => \App\Modules\Theme\Rendering\LayoutSlots::maxBlocks($slot)]) }}
                                    </span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </x-bs-admin::card>
            @endforeach
        </div>
    @endif

    <x-bs-admin::modal model="pickOpen" dismiss="closePick"
        :title="$pickSlot === '' ? '' : __('blocks.places.pick_title', ['name' => __('blocks.slot.'.$pickSlot)])"
        :subtitle="$pickSlot === '' ? null : __('blocks.places.pick_sub', ['lang' => strtoupper($pickLocale)])"
        :close-label="__('blocks.close')">
        <fieldset class="m-0 flex flex-col border-0 p-0">
            <legend class="sr-only">{{ __('blocks.places.pick_legend') }}</legend>
            @foreach ($options as $ulid => $block)
                <label class="flex min-h-hit cursor-pointer items-center gap-3 rounded-md px-2 py-2 hover:bg-surface-hover" wire:key="pl-opt-{{ $ulid }}">
                    <input type="checkbox" value="{{ $ulid }}" wire:model="picked" class="tick-box shrink-0">
                    <span class="min-w-0">
                        <span class="block text-body font-semibold text-text-strong [overflow-wrap:anywhere]">{{ $block['name'] }}</span>
                        <span class="block text-small text-text-muted">{{ $block['published'] ? __('blocks.tab_published') : __('blocks.places.option_draft') }} · {{ __('blocks.region.'.$block['region']) }}</span>
                    </span>
                </label>
            @endforeach
        </fieldset>
        <p class="m-0 mt-3 border-t border-border pt-3 text-small leading-relaxed text-text-muted">{{ __('blocks.places.pick_note') }}</p>
        <x-slot:footer>
            <x-bs-admin::button variant="outline" color="secondary" @click="hide()">{{ __('blocks.cancel') }}</x-bs-admin::button>
            <x-bs-admin::button color="primary" wire:click="savePick" wire:loading.attr="disabled" wire:target="savePick">
                <x-bs-admin::icon name="ri-check" class="size-4" /> {{ __('blocks.save') }}
            </x-bs-admin::button>
        </x-slot:footer>
    </x-bs-admin::modal>

    <x-bs-admin::toast :message="$toastMsg" :tone="$toastTone" :seq="$toastSeq" dismiss="closeToast" />
</div>
