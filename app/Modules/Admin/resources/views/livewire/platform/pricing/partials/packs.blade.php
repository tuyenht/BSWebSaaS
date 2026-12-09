@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    // $calcs: each plan's packCalc, made once by the component's render
    $cur = $packs[$pkSel] ?? null;
    $c = $cur === null ? null : $calcs[$pkSel];
    $item = $board[Index::c($pkSel)] ?? null;
    $isNew = $pkSel === 'new';
    $showErr = $c !== null && $c['errs'] !== [] && ($tried || ! $isNew);
    $freeTxt = implode(' · ', array_map(fn (array $f): string => (trim(explode(':', PricingBoard::name($f))[0]) ?: PricingBoard::name($f)), array_filter($features, fn (array $f): bool => $f['everywhere'])));
    $ym = $item['yearly'] ?? 12;
    $sellable = $c !== null && $c['waiting'] === [];
@endphp
<x-bs-admin::alert color="info" icon="ri-information" role="note">{{ __('admin.pricing_pk_info') }}</x-bs-admin::alert>

<div class="grid gap-4 min-[960px]:grid-cols-[minmax(14rem,18rem)_1fr]">
    <section class="{{ $card }} self-start" aria-labelledby="gb-pk-list-h">
        <div class="flex items-start gap-3 border-b border-border px-4 py-3">
            <div class="min-w-0 flex-1">
                <h2 id="gb-pk-list-h" class="{{ $h2 }}">{{ __('admin.pricing_pk_list') }}</h2>
                <p class="{{ $sub }}">{{ __('admin.pricing_pk_count', ['n' => count($packs)]) }}</p>
            </div>
            @if ($canEdit)
                <x-bs-admin::button size="sm" variant="outline" color="neutral" wire:click="newPack">
                    <x-bs-admin::icon name="ri-add" class="size-4" />{{ __('admin.pricing_pk_add') }}
                </x-bs-admin::button>
            @endif
        </div>
        <div class="flex flex-col gap-1 p-2">
            @foreach ($packs as $code => $p)
                @php
                    $pc = $calcs[$code];
                    [$badK, $badL] = $pc['errs'] !== [] ? ['bad', __('admin.pricing_pk_bad_fix')] : ($pc['waiting'] !== [] ? ['warn', __('admin.pricing_pk_bad_wait')] : (! $p['sold'] ? ['warn', __('admin.pricing_pk_bad_off')] : [null, null]));
                @endphp
                <button type="button" wire:key="pk-{{ $code }}" wire:click="pickPack(@js($code))" aria-pressed="{{ $code === $pkSel ? 'true' : 'false' }}"
                    class="hit-area flex flex-col items-start gap-1 rounded border border-transparent px-3 py-2 text-left text-body hover:bg-surface-hover aria-pressed:border-primary-text aria-pressed:bg-primary-soft">
                    <span class="font-medium text-text-strong [overflow-wrap:anywhere]">{{ $p['name'] !== '' ? $p['name'] : __('admin.pricing_pk_unnamed') }}
                        @if ($p['rec'])<x-bs-admin::badge soft color="info">{{ __('admin.pricing_pk_pop') }}</x-bs-admin::badge>@endif</span>
                    <small class="{{ $sub }}">{{ $pc['free'] ? __('admin.pricing_free') : ($pc['price'] === null ? '—' : Index::money($pc['price'])) }} ·
                        {{ $pc['free'] ? __('admin.pricing_pk_trial') : ($pc['n'] === 1 ? __('admin.pricing_pk_base_only') : __('admin.pricing_pk_save_pct', ['n' => $pc['save']])) }}</small>
                    @if ($badK)<x-bs-admin::badge soft :color="$tone[$badK]">{{ $badL }}</x-bs-admin::badge>@endif
                </button>
            @endforeach
        </div>
    </section>

    @if ($cur !== null)
        @php
            [$stK, $stL] = $c['errs'] !== [] ? ['bad', __('admin.pricing_pk_bad_fix')] : (! $sellable ? ['warn', __('admin.pricing_pk_wait', ['list' => implode(', ', $c['waiting'])])] : ($cur['sold'] ? ['ok', __('admin.pricing_pk_selling')] : ['info', __('admin.pricing_pk_draft')]));
            $profit = $c['price'] === null ? null : $c['price'] - $c['cost'];
        @endphp
        <section class="{{ $card }}" aria-labelledby="gb-pk-h" wire:key="pk-ed-{{ $pkSel }}">
            <div class="flex items-start gap-3 border-b border-border px-4 py-3">
                <div class="min-w-0 flex-1">
                    <h2 id="gb-pk-h" class="{{ $h2 }}">{{ $cur['name'] !== '' ? $cur['name'] : __('admin.pricing_pk_new') }}</h2>
                    <p class="{{ $sub }}">{{ $cur['fit'] !== '' ? $cur['fit'] : __('admin.pricing_pk_no_fit') }}</p>
                </div>
                <x-bs-admin::badge soft :color="$tone[$stK]">{{ $stL }}</x-bs-admin::badge>
            </div>
            <div class="flex flex-col gap-4 p-4">
                @if ($pkFail !== '')
                    <x-bs-admin::alert color="danger" icon="ri-error-warning" role="alert">{{ $pkFail }}</x-bs-admin::alert>
                @endif
                @if ($showErr)
                    <x-bs-admin::alert color="danger" icon="ri-error-warning">
                        <b>{{ __('admin.pricing_pk_err_title') }}</b>
                        <ul class="m-0 mt-1 ps-4.5">@foreach ($c['errs'] as $e)<li>{{ $e }}</li>@endforeach</ul>
                    </x-bs-admin::alert>
                @elseif ($c['warn'] !== '')
                    <x-bs-admin::alert color="warning" icon="ri-alert" role="status">{{ $c['warn'] }}</x-bs-admin::alert>
                @endif

                <div class="grid gap-3 min-[720px]:grid-cols-2">
                    <div class="flex flex-col gap-1.5">
                        <label for="gb-pk-n" class="text-body font-medium text-text-strong">{{ __('admin.pricing_pk_name') }}</label>
                        <input id="gb-pk-n" type="text" wire:model.live.blur="packs.{{ $pkSel }}.name" maxlength="{{ Index::NAME_MAX }}" @readonly($ro)
                            aria-invalid="{{ $showErr && trim($cur['name']) === '' ? 'true' : 'false' }}" class="field {{ $input }}">
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="gb-pk-f" class="text-body font-medium text-text-strong">{{ __('admin.pricing_pk_fit') }}</label>
                        <input id="gb-pk-f" type="text" wire:model.live.blur="packs.{{ $pkSel }}.fit" maxlength="{{ Index::FIT_MAX }}" @readonly($ro) class="field {{ $input }}">
                    </div>
                </div>
                @if ($freeTxt !== '')
                    <p class="m-0 text-body text-text"><b>{{ __('admin.pricing_pk_free_all') }}</b> {{ $freeTxt }}.</p>
                @endif

                <div class="grid gap-4 min-[960px]:grid-cols-2">
                    <fieldset class="m-0 flex min-w-0 flex-col rounded border border-border p-3">
                        <legend class="px-1 text-body font-semibold text-text-strong">{{ __('admin.pricing_ft_rest_title') }}</legend>
                        @foreach ($features as $fcode => $f)
                            @continue($f['everywhere'])
                            @php $q = (int) ($cur['comps'][$fcode] ?? 0); @endphp
                            {{-- board .gb-fi: a row of a target's height, a dashed line between rows --}}
                            <div class="flex min-h-control items-center justify-between gap-3 border-b border-dashed border-border py-1 last:border-b-0 any-pointer-coarse:min-h-hit" wire:key="pkf-{{ $pkSel }}-{{ $fcode }}">
                                <label class="flex min-w-0 items-center gap-2.5 text-body">
                                    <input type="checkbox" class="size-4.5 shrink-0" @checked($q > 0) @disabled($ro) wire:click="toggleComponent(@js($fcode))">
                                    <span class="[overflow-wrap:anywhere]">{{ PricingBoard::name($f) }}@if ($q > 1) × {{ $q }}@endif
                                        @if ($f['soon'])<x-bs-admin::badge soft color="warning">{{ __('admin.pricing_soon') }}</x-bs-admin::badge>@endif</span>
                                </label>
                                <span class="shrink-0 text-caption tabular-nums text-text-muted">{{ $f['price'] === null ? '—' : Index::money($f['price']) }}</span>
                            </div>
                        @endforeach
                    </fieldset>

                    <div class="flex flex-col gap-3">
                        <dl aria-label="{{ __('admin.pricing_pk_sum_aria') }}" class="m-0 flex flex-col gap-2 rounded border border-border bg-surface-muted p-3 text-body [&>div]:flex [&>div]:items-center [&>div]:justify-between [&>div]:gap-3 [&_dd]:m-0 [&_dd]:font-semibold [&_dd]:tabular-nums">
                            <div><dt>{{ __('admin.pricing_pk_retail', ['n' => $c['n']]) }}</dt><dd><s>{{ Index::money($c['retail']) }}</s></dd></div>
                            @if ($isNew)
                                <div><dt><label for="gb-pk-p">{{ __('admin.pricing_pk_price') }}</label></dt><dd class="inline-flex items-center gap-1.5">
                                    <input id="gb-pk-p" type="text" inputmode="numeric" wire:model.live.blur="packs.new.price" @readonly($ro) class="field {{ $input }} w-28 text-right"
                                        aria-invalid="{{ $showErr && $c['price'] === null ? 'true' : 'false' }}"><span aria-hidden="true">₫</span></dd></div>
                            @else
                                <div><dt>{{ __('admin.pricing_pk_price') }}</dt><dd class="inline-flex items-center gap-2">{{ $c['free'] ? __('admin.pricing_free') : ($c['price'] === null ? '—' : Index::money($c['price'])) }}
                                    @if ($canEdit && ! $c['free'])
                                        <x-bs-admin::button size="sm" variant="outline" color="neutral" wire:click="openPlanPrice({{ \Illuminate\Support\Js::from(Index::c($pkSel)) }})" :aria-label="__('admin.pricing_pk_price_aria', ['name' => $cur['name']])">
                                            <x-bs-admin::icon name="ri-pencil" class="size-4" />{{ __('admin.pricing_change_price') }}
                                        </x-bs-admin::button>
                                    @endif</dd></div>
                            @endif
                            <div><dt>{{ __('admin.pricing_pk_saving') }}</dt><dd>{{ $c['free'] ? __('admin.pricing_free') : ($c['retail'] > 0 && $c['price'] ? Index::money(max(0, $c['retail'] - $c['price'])).' ('.$c['save'].'%)' : '—') }}</dd></div>
                            <div><dt>{{ __('admin.pricing_pk_year', ['m' => $ym]) }}</dt><dd>{{ $c['price'] === null ? '—' : Index::money($c['price'] * $ym) }}</dd></div>
                            <div><dt>{{ __('admin.pricing_pk_net') }}</dt><dd>{{ $c['price'] === null ? '—' : Index::money($c['price']) }}</dd></div>
                            <div><dt>{{ __('admin.pricing_pk_cost') }}</dt><dd>{{ Index::money($c['cost']) }}</dd></div>
                            <div><dt>{{ __('admin.pricing_pk_profit') }}</dt><dd>{{ $profit === null ? '—' : Index::money($profit) }}</dd></div>
                        </dl>

                        <fieldset class="m-0 flex flex-col gap-2 rounded border border-border p-3">
                            <legend class="px-1 text-body font-semibold text-text-strong">{{ __('admin.pricing_pk_ai') }}</legend>
                            <div class="flex items-center justify-between gap-3">
                                <label for="gb-pk-aw" class="text-body">{{ __('admin.pricing_pk_ai_words') }}</label>
                                <span class="inline-flex items-center gap-1.5"><input id="gb-pk-aw" type="text" inputmode="numeric" wire:model.live.blur="packs.{{ $pkSel }}.aiW" @readonly($ro) class="field {{ $input }} w-28 text-right"><span>{{ __('admin.pricing_unit_words') }}</span></span>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <label for="gb-pk-ai" class="text-body">{{ __('admin.pricing_pk_ai_images') }}</label>
                                <span class="inline-flex items-center gap-1.5"><input id="gb-pk-ai" type="text" inputmode="numeric" wire:model.live.blur="packs.{{ $pkSel }}.aiI" @readonly($ro) class="field {{ $input }} w-20 text-right"><span>{{ __('admin.pricing_unit_images') }}</span></span>
                            </div>
                            <p class="{{ $sub }}">{{ __('admin.pricing_pk_ai_cost', ['cost' => Index::money((int) ($item['cost'] ?? 0))]) }}</p>
                        </fieldset>

                        <div class="flex items-center gap-2.5">
                            <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $cur['rec'] ? 'true' : 'false' }}" aria-label="{{ __('admin.pricing_pk_pop_aria') }}" @disabled($ro) wire:click="togglePackFlag('rec')"></button>
                            <span class="text-body">{{ __('admin.pricing_pk_pop_label') }}</span>
                        </div>
                        <div class="flex items-center gap-2.5">
                            <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $cur['sold'] ? 'true' : 'false' }}" aria-label="{{ __('admin.pricing_pk_sold_aria') }}"
                                @disabled($ro || (! $cur['sold'] && (! $sellable || $c['errs'] !== []))) wire:click="togglePackFlag('sold')"></button>
                            <span class="text-body">{{ ! $sellable ? __('admin.pricing_pk_sold_wait') : ($c['errs'] !== [] ? __('admin.pricing_pk_sold_fix') : ($cur['sold'] ? __('admin.pricing_pk_sold_on') : __('admin.pricing_pk_sold_draft'))) }}</span>
                        </div>
                        @if ($canEdit && $isNew)
                            <div>
                                <x-bs-admin::button size="sm" variant="ghost" wire:click="dropDraft">
                                    <x-bs-admin::icon name="ri-delete-bin" class="size-4" />{{ __('admin.pricing_pk_drop') }}
                                </x-bs-admin::button>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </section>
    @endif
</div>
