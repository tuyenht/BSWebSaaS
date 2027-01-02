{{--
    The product group a search is kept to, chosen before the words ($rwGroups: RowsHeader::searchGroups). The first
    choice is the whole website; on the results page the group of that search ($searchCategory) stays chosen.
--}}
@php($sfGroup = $searchCategory ?? null)
        <select class="sf-rw__cat" name="{{ \App\Modules\Storefront\Search\ProductGroup::PARAMETER }}" aria-label="{{ __('storefront.product_groups') }}">
            <option value="">{{ __('storefront.all') }}</option>
            @foreach ([...$rwGroups['items'], ...array_filter($rwGroups['below'], static fn (array $group): bool => $group['value'] === $sfGroup)] as $group)
            <option value="{{ $group['value'] }}" @selected($group['value'] === $sfGroup)>{{ $group['label'] }}</option>
            @endforeach
        </select>
