@php
    use App\Modules\Admin\Livewire\Platform\Pricing\Index;
    use App\Modules\Admin\Support\Pricing\PricingBoard;

    $num = fn (int $n): string => \Illuminate\Support\Number::format($n, locale: app()->getLocale());
    $packsAi = array_filter($board, fn (array $i): bool => $i['kind'] === 'ai_pack');
    $groups = [
        ['rec' => 'monthly', 'title' => __('admin.pricing_ad_sub_title'), 'sub' => __('admin.pricing_ad_sub_sub')],
        ['rec' => 'once', 'title' => __('admin.pricing_ad_once_title'), 'sub' => __('admin.pricing_ad_once_sub')],
    ];
@endphp
<x-bs-admin::alert color="info" icon="ri-information" role="note">{{ __('admin.pricing_ad_info') }}</x-bs-admin::alert>

@foreach ($groups as $gi => $g)
    <section class="{{ $card }}" aria-labelledby="gb-ad-h{{ $gi }}">
        <div class="flex items-start gap-3 border-b border-border px-4 py-3">
            <div class="min-w-0 flex-1">
                <h2 id="gb-ad-h{{ $gi }}" class="{{ $h2 }}">{{ $g['title'] }}</h2>
                <p class="{{ $sub }}">{{ $g['sub'] }}</p>
            </div>
            @if ($canEdit)
                <x-bs-admin::button size="sm" variant="outline" color="neutral" wire:click="openAddon(null, {{ \Illuminate\Support\Js::from($g['rec']) }}, 'words')">
                    <x-bs-admin::icon name="ri-add" class="size-4" />{{ __('admin.pricing_pk_add') }}
                </x-bs-admin::button>
            @endif
        </div>
        <x-bs-admin::table>
            <caption class="sr-only">{{ $g['title'] }}</caption>
            <thead><tr>
                <th scope="col">{{ __('admin.pricing_ad_col_pack') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ad_col_n') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ad_col_price') }}</th>
                <th scope="col" class="text-right">{{ __('admin.pricing_ad_col_unit') }}</th>
                <th scope="col">{{ __('admin.pricing_pr_col_floor') }}</th>
                <th scope="col">{{ __('admin.pricing_ad_col_sold') }}</th>
                <th scope="col">{{ __('admin.pricing_ad_col_rec') }}</th>
                <th scope="col"><span class="sr-only">{{ __('admin.pricing_actions') }}</span></th>
            </tr></thead>
            <tbody>
                @foreach ($packsAi as $code => $a)
                    @continue($a['recurrence'] !== $g['rec'])
                    @php
                        $name = PricingBoard::name($a);
                        $words = $a['book'] === 'words';
                        $units = (int) ($a['units'] ?? 0);
                        $price = (int) ($a['price'] ?? 0);
                        $fl = $a['floor'];
                        [$fk, $flL] = $fl === null ? ['', __('admin.pricing_floor_wait')] : ($price >= $fl ? ($price === $fl ? ['warn', __('admin.pricing_floor_equal')] : ['ok', __('admin.pricing_floor_above')]) : ['bad', __('admin.pricing_floor_below')]);
                        $sold = $addSold[Index::k($code)] ?? false;
                        $rec = $addRec[Index::k($code)] ?? false;
                    @endphp
                    <tr wire:key="ad-{{ $code }}" @class(['text-text-muted' => ! $sold])>
                        <th scope="row" class="border-b border-border px-3 py-3 text-left align-middle font-medium text-text-strong [tr:last-child>&]:border-0">{{ $name }}<br>
                            <small class="{{ $sub }} font-normal">{{ $words ? __('admin.pricing_ad_book_words') : __('admin.pricing_ad_book_images') }}@if ($g['rec'] === 'monthly' && $a['customers'] > 0) · {{ __('admin.pricing_ad_subs', ['n' => $num($a['customers'])]) }}@endif</small></th>
                        <td class="text-right tabular-nums">{{ $num($units) }} {{ $words ? __('admin.pricing_unit_words') : __('admin.pricing_unit_images') }}</td>
                        <td class="text-right tabular-nums">{{ $a['price'] === null ? '—' : Index::money($price).($g['rec'] === 'monthly' ? __('admin.pricing_per_month') : '') }}</td>
                        <td class="text-right tabular-nums">{{ $units < 1 || $a['price'] === null ? '—' : ($words ? __('admin.pricing_ad_unit_words', ['p' => Index::money($price / $units * 1000)]) : __('admin.pricing_ad_unit_images', ['p' => Index::money($price / $units)])) }}</td>
                        <td><x-bs-admin::badge soft :color="$tone[$fk]">{{ $flL }}</x-bs-admin::badge>@if ($fl !== null)<br><small class="{{ $sub }} tabular-nums">{{ Index::money($fl) }}</small>@endif</td>
                        <td>
                            <span class="inline-flex items-center gap-2">
                                <button type="button" class="switch hit-area" role="switch" aria-checked="{{ $sold ? 'true' : 'false' }}" aria-label="{{ __('admin.pricing_ad_sold_aria', ['name' => $name]) }}"
                                    @disabled($ro) wire:click="toggleAddon(@js($code), 'sold')"></button>
                                <span class="{{ $sub }}">{{ $sold ? __('admin.pricing_ad_sold_on') : __('admin.pricing_off_sale') }}</span>
                            </span>
                        </td>
                        <td>
                            <x-bs-admin::button size="sm" variant="ghost" color="primary" :aria-pressed="$rec ? 'true' : 'false'" :disabled="$ro" wire:click="toggleAddon({{ \Illuminate\Support\Js::from($code) }}, 'rec')"
                                :aria-label="__($words ? 'admin.pricing_ad_rec_aria_words' : 'admin.pricing_ad_rec_aria_images', ['name' => $name])">
                                <x-bs-admin::icon :name="$rec ? 'ri-star-fill' : 'ri-star'" class="size-4" />{{ $rec ? __('admin.pricing_pk_pop') : __('admin.pricing_ad_set_rec') }}
                            </x-bs-admin::button>
                        </td>
                        <td>
                            @if ($canEdit)
                                <x-bs-admin::button size="sm" variant="outline" color="neutral" wire:click="openAddon({{ \Illuminate\Support\Js::from($code) }})" :aria-label="__('admin.pricing_ad_edit_aria', ['name' => $name])">
                                    <x-bs-admin::icon name="ri-pencil" class="size-4" />{{ __('admin.pricing_edit') }}
                                </x-bs-admin::button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-bs-admin::table>
    </section>
@endforeach
