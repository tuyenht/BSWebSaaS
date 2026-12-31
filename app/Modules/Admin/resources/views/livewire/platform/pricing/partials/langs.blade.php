@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    $defL = $locLabel('vi');
    $status = function (string $code, string $loc) use ($board, $tr): array {
        if ($loc === 'vi') {
            return ['info', 'ri-flag', __('admin.pricing_tr_source')];
        }
        $cell = $tr[$loc][Index::k($code)] ?? null;
        if ($cell === null || trim($cell['name']) === '') {
            return ['bad', 'ri-error-warning', __('admin.pricing_tr_missing')];
        }
        $st = $board[$code]['texts'][$loc]['status'] ?? 'ai_draft';

        return $st === 'approved' || $cell['approve'] ? ['ok', 'ri-check', __('admin.pricing_tr_ok')] : ['warn', 'ri-robot-2', __('admin.pricing_tr_ai')];
    };
    $selP = $board[Index::c($trPlan)] ?? null;
    $src = $tr['vi'][$trPlan] ?? null;
    $cur = $tr[$trLoc][$trPlan] ?? null;
    $isDef = $trLoc === 'vi';
    [$k, , $stL] = $selP === null ? ['', '', ''] : $status(Index::c($trPlan), $trLoc);
    $benLines = $cur === null ? 0 : count(array_filter(array_map('trim', explode("\n", $cur['ben'])), fn (string $l): bool => $l !== ''));
    $benBad = ! $isDef && $cur !== null && trim($cur['name']) !== '' && ($benLines < 3 || $benLines > 12);
@endphp
<section class="{{ $card }}" aria-labelledby="gb-tr-h">
    <div class="flex flex-wrap items-start gap-3 border-b border-border px-4 py-3">
        <div class="flex min-w-0 flex-1 flex-col gap-1">
            <h2 id="gb-tr-h" tabindex="-1" class="{{ $h2 }}">{{ __('admin.pricing_tr_title') }}</h2>
            <p class="{{ $sub }}">{{ __('admin.pricing_tr_sub', ['lang' => $defL]) }}</p>
        </div>
        @if ($canEdit)
            <x-bs-admin::button size="sm" wire:click="translateMissing" :disabled="! $aiOn || $aiEmpty === []" wire:loading.attr="disabled" wire:target="translateMissing,translateNext,translateCell">
                <x-bs-admin::icon name="ri-translate-2" class="size-4" />{{ $aiEmpty === [] ? __('admin.pricing_tr_ai_none') : __('admin.pricing_tr_ai_all', ['n' => count($aiEmpty)]) }}
            </x-bs-admin::button>
        @endif
    </div>
    <x-bs-admin::table>
        <caption class="sr-only">{{ __('admin.pricing_tr_caption') }}</caption>
        <thead><tr>
            <th scope="col">{{ __('admin.pricing_pr_col_plan') }}</th>
            @foreach (PricingBoard::LOCALES as $l)
                <th scope="col">{{ $locLabel($l) }}@if ($l === 'vi') · {{ __('admin.pricing_tr_default') }}@endif</th>
            @endforeach
        </tr></thead>
        <tbody>
            @foreach ($plans as $code => $p)
                <tr wire:key="tr-{{ $code }}">
                    <th scope="row" class="border-b border-border px-3 py-3 text-left align-middle font-medium text-text-strong [tr:last-child>&]:border-0">{{ PricingBoard::name($p) }}</th>
                    @foreach (PricingBoard::LOCALES as $l)
                        @php [$ck, $ci, $cl] = $status($code, $l); @endphp
                        <td>
                            <x-bs-admin::button id="gb-tr-cell-{{ Index::k($code) }}-{{ $l }}" size="sm" variant="ghost" color="primary" :aria-pressed="Index::k($code) === $trPlan && $l === $trLoc ? 'true' : 'false'" wire:click="pickCell({{ \Illuminate\Support\Js::from($code) }}, {{ \Illuminate\Support\Js::from($l) }})"
                                :aria-label="__('admin.pricing_tr_cell_aria', ['plan' => PricingBoard::name($p), 'lang' => $locLabel($l), 'status' => $cl])">
                                <x-bs-admin::badge soft :color="$tone[$ck]"><x-bs-admin::icon :name="$ci" class="size-3.5" />{{ $cl }}</x-bs-admin::badge>
                            </x-bs-admin::button>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </x-bs-admin::table>
</section>

@if ($selP !== null && $src !== null && $cur !== null)
    <section class="{{ $card }}" aria-labelledby="gb-tre-h" wire:key="tre-{{ $trPlan }}-{{ $trLoc }}">
        <div class="flex items-start gap-3 border-b border-border px-4 py-3">
            <div class="min-w-0 flex-1">
                <h2 id="gb-tre-h" class="{{ $h2 }}">{{ PricingBoard::name($selP) }} · {{ $locLabel($trLoc) }}</h2>
                <p class="{{ $sub }}">{{ $isDef ? __('admin.pricing_tr_source') : __('admin.pricing_tr_edit_sub', ['lang' => $locLabel($trLoc)]) }}</p>
            </div>
            <x-bs-admin::badge soft :color="$tone[$k]">{{ $stL }}</x-bs-admin::badge>
        </div>
        <div class="grid gap-4 p-4 min-[960px]:grid-cols-2">
            <div aria-label="{{ __('admin.pricing_tr_source') }}" class="flex flex-col gap-2 rounded border border-border bg-surface-muted p-3 text-body">
                <b>{{ __('admin.pricing_tr_source') }} · {{ $defL }}</b>
                <div><span class="{{ $sub }}">{{ __('admin.pricing_pk_name') }}</span><div class="font-medium text-text-strong">{{ $src['name'] }}</div></div>
                <div><span class="{{ $sub }}">{{ __('admin.pricing_pk_fit') }}</span><div>{{ $src['fit'] }}</div></div>
                <div><span class="{{ $sub }}">{{ __('admin.pricing_tr_benefits') }}</span>
                    <ul class="m-0 ps-4.5">@foreach (array_filter(explode("\n", $src['ben'])) as $b)<li>{{ $b }}</li>@endforeach</ul></div>
            </div>
            <div class="flex flex-col gap-3">
                @if ($isDef)
                    <p class="{{ $sub }}">{{ __('admin.pricing_tr_default_note') }}</p>
                @else
                    <div class="flex flex-col gap-1.5">
                        <label for="gb-tr-n" class="text-body font-medium text-text-strong">{{ __('admin.pricing_pk_name') }}</label>
                        <input id="gb-tr-n" type="text" lang="{{ $trLoc }}" wire:model.live.blur="tr.{{ $trLoc }}.{{ $trPlan }}.name" maxlength="{{ Index::NAME_MAX }}" @readonly($ro) wire:loading.attr="readonly" wire:target="translateMissing,translateNext,translateCell"
                            aria-describedby="gb-tr-nc" class="field {{ $input }}">
                        <span id="gb-tr-nc" class="text-caption text-text-muted tabular-nums">{{ mb_strlen($cur['name']) }}/{{ Index::NAME_MAX }}</span>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="gb-tr-f" class="text-body font-medium text-text-strong">{{ __('admin.pricing_pk_fit') }}</label>
                        <input id="gb-tr-f" type="text" lang="{{ $trLoc }}" wire:model.live.blur="tr.{{ $trLoc }}.{{ $trPlan }}.fit" maxlength="{{ Index::FIT_MAX }}" @readonly($ro) wire:loading.attr="readonly" wire:target="translateMissing,translateNext,translateCell" class="field {{ $input }}">
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="gb-tr-b" class="text-body font-medium text-text-strong">{{ __('admin.pricing_tr_ben_label') }}</label>
                        <textarea id="gb-tr-b" lang="{{ $trLoc }}" rows="4" wire:model.live.blur="tr.{{ $trLoc }}.{{ $trPlan }}.ben" @readonly($ro) wire:loading.attr="readonly" wire:target="translateMissing,translateNext,translateCell"
                            aria-invalid="{{ $benBad ? 'true' : 'false' }}" @if ($benBad) aria-describedby="gb-tr-bh" @endif
                            class="field {{ $input }} min-h-22 resize-y py-2"></textarea>
                        @if ($benBad)
                            <p id="gb-tr-bh" class="m-0 flex items-start gap-1.5 text-small text-danger-text"><x-bs-admin::icon name="ri-error-warning" class="mt-0.5 size-4 shrink-0" />{{ __('admin.pricing_tr_ben_err') }}</p>
                        @endif
                    </div>
                    @if ($canEdit && in_array([$trLoc, $trPlan], $aiEmpty, true))
                        <div>
                            <x-bs-admin::button size="sm" wire:click="translateCell" :disabled="! $aiOn" wire:loading.attr="disabled" wire:target="translateMissing,translateNext,translateCell">
                                <x-bs-admin::icon name="ri-translate-2" class="size-4" />{{ __('admin.pricing_tr_ai_one') }}
                            </x-bs-admin::button>
                        </div>
                    @endif
                    @if ($k === 'warn')
                        <x-bs-admin::alert color="warning" icon="ri-robot-2" role="status">{{ __('admin.pricing_tr_ai_note', ['lang' => $defL]) }}</x-bs-admin::alert>
                        @if ($canEdit)
                            <div>
                                <x-bs-admin::button size="sm" color="primary" wire:click="approveCell">
                                    <x-bs-admin::icon name="ri-check" class="size-4" />{{ __('admin.pricing_tr_approve') }}
                                </x-bs-admin::button>
                            </div>
                        @endif
                    @endif
                @endif
            </div>
        </div>
    </section>
@endif
