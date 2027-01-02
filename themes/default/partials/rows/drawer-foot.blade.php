{{-- What the saved header puts under the links of the phone menu ($headerRows['drawer']: RowsHeader), in the order it was saved. --}}
                        <div class="sf-drawer__foot sf-rw sf-rw__drawer">
                            @foreach ($headerRows['drawer'] as $rwItem)
@if (in_array($rwItem['view'], ['theme::partials.drawer-langs', 'theme::partials.drawer-size'], true))
@include($rwItem['view'], $rwItem['data'])
@else
                            <div class="sf-drawer__blk"@isset($rwItem['mark']) data-ch="{{ $rwItem['mark'] }}"@endisset>
@include($rwItem['view'], $rwItem['data'])
                            </div>
@endif
                            @endforeach
                        </div>
