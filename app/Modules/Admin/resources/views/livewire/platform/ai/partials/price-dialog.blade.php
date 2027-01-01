{{-- «Giá vốn»: a model's prices by date and the form for a new one. The note under the prompt cache's fields follows what
     is typed: micro() reads an amount as AiPriceEditor::amount() does, and the write price is AiGateway's 1.25 times the
     input, rounded up. A refused save puts the focus in the first field to correct, which may be out of sight. The amounts
     take no typing while the day chosen is asked about or a price is saved: the answer may change them. --}}
@php
    use App\Modules\Admin\Models\Ai\AiModelPrice;
    use App\Modules\Admin\Support\Ai\Console\AiPriceEditor as Prices;
    use App\Modules\Admin\Support\Ai\StoredModelPrices;
    use Carbon\CarbonImmutable;

    $editor = app(Prices::class);
    $lab = 'text-body font-medium text-text-strong';
    $hint = 'm-0 text-small text-text-muted [overflow-wrap:anywhere]';
    $ids = ['in' => 'ai-g-in', 'out' => 'ai-g-out', 'image' => 'ai-g-img', 'search' => 'ai-g-srch', 'from' => 'ai-g-from', 'write' => 'ai-g-cw', 'read' => 'ai-g-cr'];
    $caches = array_values(array_intersect($prKinds, Prices::CACHE));
    // one line at the end for each thing to correct, however many fields have it (`error` keeps the inputs from saying it too)
    $wrong = array_values(array_unique(array_filter([...array_map(fn (string $kind): string => $errors->first('prTyped.'.$kind), $prKinds), $errors->first('prFrom')])));
    $toCorrect = fn (string $field): ?string => $errors->has($field) ? 'ai-g-error-'.array_search($errors->first($field), $wrong, true) : null;
    $states = ['now' => ['success', 'pr_now'], 'next' => ['warning', 'pr_next'], 'old' => ['secondary', 'pr_old']];
@endphp
<div x-data="{ busy: false,
        micro(typed) { const text = String(typed ?? '').trim(), parts = /^([0-9]{1,9})(?:[.,]([0-9]{1,6}))?$/.exec(text);
            const micro = parts === null || /^1[.,]000$/.test(text) ? 0 : Number(parts[1]) * 1000000 + Number((parts[2] ?? '').padEnd(6, '0'));
            return micro <= {{ StoredModelPrices::MOST }} ? micro : 0; },
        usd(micro) { const rest = String(micro % 1000000).padStart(6, '0').replace(/0+$/, ''); return micro === 0 ? '' : ' (' + Math.floor(micro / 1000000) + (rest === '' ? '' : {{ Js::from(app()->getLocale() === 'vi' ? ',' : '.') }} + rest) + ')'; },
        note() { const input = this.micro($wire.prTyped.in);
            return {{ Js::from(__('admin.aic.pr_cache_blank', ['write' => '{write}', 'read' => '{read}'])) }}.replace('{write}', this.usd(Math.floor((input * 5 + 3) / 4))).replace('{read}', this.usd(input)); },
        blank(kind) { return String($wire.prTyped[kind] ?? '').trim() === ''; },
        async save() { if (this.busy) { return; } this.busy = true; try { await $wire.savePrice({ ...$wire.prTyped }); this.$nextTick(() => {{ Js::from(array_values($ids)) }}.map((id) => document.getElementById(id)).find((field) => field?.matches('[aria-invalid=true]'))?.focus()); } finally { this.busy = false; } } }">
<x-bs-admin::modal model="prOpen" size="wide" wire:loading.attr="aria-busy" wire:target="openPrice,savePrice"
    :title="__('admin.aic.pr_title', ['name' => $prName])" :subtitle="__('admin.aic.pr_sub')" :close-label="__('admin.aic.pr_close')">
    @if ($prHistory !== [])
        {{-- takes the focus so that the arrow keys can scroll it where the columns do not fit --}}
        <div class="relative shrink-0 overflow-x-auto focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-text" tabindex="0" role="region" aria-label="{{ __('admin.aic.pr_history') }}">
            <table class="w-full min-w-[26.25rem] border-collapse text-body tabular-nums [&_td]:border-b [&_td]:border-border [&_td]:px-3 [&_td]:py-2.5 [&_td]:align-top [&_th]:border-b [&_th]:border-border [&_th]:bg-surface-muted [&_th]:px-3 [&_th]:py-2.5 [&_th]:text-start [&_th]:text-small [&_th]:font-semibold [&_th]:text-text-muted">
                <caption class="sr-only">{{ __('admin.aic.pr_history') }}</caption>
                <thead>
                    <tr>
                        @foreach (['pr_col_from', 'pr_col_price', 'pr_col_state'] as $col)
                            <th scope="col">{{ __('admin.aic.'.$col) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($prHistory as $row)
                        @php [$tone, $word] = $states[$row['state']]; @endphp
                        <tr wire:key="ai-price-{{ $row['from'] }}">
                            <td>{{ $date(CarbonImmutable::parse($row['from'])) }}</td>
                            <td>{{ $priceText((new AiModelPrice)->forceFill($row['price'])) }}</td>
                            <td><x-bs-admin::badge :color="$tone" soft pill class="whitespace-nowrap">{{ __('admin.aic.'.$word) }}</x-bs-admin::badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div>
    <div class="grid grid-cols-1 gap-3 min-[600px]:grid-cols-2">
        @foreach (array_values(array_diff($prKinds, Prices::CACHE)) as $i => $kind)
            @php $optional = $editor->mayBeEmpty($kind, $prKinds, $prHistory, $prFrom); @endphp
            <div class="flex flex-col gap-1.5" wire:key="ai-price-field-{{ $kind }}">
                <label for="{{ $ids[$kind] }}" class="{{ $lab }}">{{ __('admin.aic.pr_'.$kind) }}</label>
                <x-bs-admin::input :id="$ids[$kind]" wire:model="prTyped.{{ $kind }}" wire:loading.attr="readonly" wire:target="prFrom,savePrice" inputmode="decimal" autocomplete="off" :placeholder="__($optional ? 'admin.aic.pr_free_ph' : 'admin.aic.pr_ph')" :autofocus="$i === 0" :aria-required="$optional ? null : 'true'"
                    error="none" :aria-invalid="$toCorrect('prTyped.'.$kind) !== null ? 'true' : null" :aria-describedby="$toCorrect('prTyped.'.$kind)" />
            </div>
        @endforeach
        <div class="flex flex-col gap-1.5">
            <label for="ai-g-from" class="{{ $lab }}">{{ __('admin.aic.pr_from') }}</label>
            <x-bs-admin::input id="ai-g-from" type="date" wire:model.live="prFrom" :min="$time->now()->toDateString()" :max="$editor->lastDay()" aria-required="true"
                error="none" :aria-invalid="$toCorrect('prFrom') !== null ? 'true' : null" :aria-describedby="$toCorrect('prFrom')" />
        </div>
    </div>
    @php $refilled = $prRefilled !== '' ? __('admin.aic.pr_refilled', ['date' => $date($time->toStorage($prRefilled))]) : ''; @endphp
    @if ($refilled !== '')
        <p aria-hidden="true" class="{{ $hint }} mt-2">{{ $refilled }}</p>
    @endif
    {{-- always there, so that a screen reader says the line as it comes --}}
    <x-bs-admin::sr-live id="ai-g-refilled">{{ $refilled }}</x-bs-admin::sr-live>
    </div>

    @if ($caches !== [])
        <fieldset class="m-0 flex flex-col gap-2 border-0 p-0" aria-describedby="ai-g-cache">
            <legend class="mb-2 p-0 {{ $lab }}">{{ __('admin.aic.pr_cache') }}</legend>
            <p id="ai-g-cache" class="{{ $hint }}">{{ __('admin.aic.pr_cache_hint') }}</p>
            <div class="grid grid-cols-1 gap-3 min-[600px]:grid-cols-2">
                @foreach ($caches as $kind)
                    <div class="flex flex-col gap-1.5" wire:key="ai-price-field-{{ $kind }}">
                        <label for="{{ $ids[$kind] }}" class="{{ $lab }}">{{ __('admin.aic.pr_'.$kind) }}</label>
                        <x-bs-admin::input :id="$ids[$kind]" wire:model="prTyped.{{ $kind }}" wire:loading.attr="readonly" wire:target="prFrom,savePrice" inputmode="decimal" autocomplete="off" :placeholder="__('admin.aic.pr_cache_ph')"
                            error="none" :aria-invalid="$toCorrect('prTyped.'.$kind) !== null ? 'true' : null" :aria-describedby="$toCorrect('prTyped.'.$kind)" />
                    </div>
                @endforeach
            </div>
            <div x-show="blank('write') || blank('read')" x-cloak><x-bs-admin::alert color="info" icon="ri-calculator" role="note"><span x-text="note()" wire:ignore></span></x-bs-admin::alert></div>
        </fieldset>
    @endif

    @foreach ($wrong as $i => $message)
        <x-bs-admin::field-error :id="'ai-g-error-'.$i">{{ $message }}</x-bs-admin::field-error>
    @endforeach
    <x-slot:footer>
        <x-bs-admin::button variant="outline" color="secondary" x-on:click="hide()">{{ __('admin.cancel') }}</x-bs-admin::button>
        <x-bs-admin::button color="primary" x-on:click="save()" wire:loading.attr="aria-busy" wire:target="savePrice"><x-bs-admin::icon name="ri-add" class="size-[1.15em] shrink-0" />{{ __('admin.aic.pr_add') }}</x-bs-admin::button>
    </x-slot:footer>
</x-bs-admin::modal>
</div>
