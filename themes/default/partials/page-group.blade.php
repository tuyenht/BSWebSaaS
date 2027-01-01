{{-- The pages of the same group beside a page («Có cột bên», board 27): PageGroup::of(), the one being read marked. --}}
                <nav class="sf-beside__group" aria-labelledby="sf-beside-title">
                    <h2 class="sf-beside__title" id="sf-beside-title">{{ __('storefront.same_group') }}</h2>
                    <ul class="sf-beside__list">
@foreach ($sideGroup as $item)
                        <li><a class="sf-beside__link" href="{{ $item['url'] }}"@if ($item['current']) aria-current="page"@endif>{{ $item['name'] }}</a></li>
@endforeach
                    </ul>
                </nav>
