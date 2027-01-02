                        <button type="button" class="sf-fs" data-fs-toggle
                            aria-label="{{ __('storefront.text_size_state', ['size' => $sfSizes['m']]) }}"
                            @foreach ($sfSizes as $step => $sfSizeName) data-label-{{ $step }}="{{ $sfSizeName }}" data-aria-{{ $step }}="{{ __('storefront.text_size_state', ['size' => $sfSizeName]) }}" @endforeach
                        >@include('theme::partials.sf-icon', ['name' => 'text-size', 'size' => 16])<span>{{ __('storefront.text_size') }}<span class="sf-fs__value">: <span data-fs-value>{{ $sfSizes['m'] }}</span></span></span></button>
