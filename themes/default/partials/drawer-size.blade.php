                                <div class="sf-drawer__blk sf-drawer__row sf-drawer__fs"@isset($rwItem['mark']) data-ch="{{ $rwItem['mark'] }}"@endisset data-fs-set>
                                    <div class="sf-drawer__fh"><span class="sf-drawer__aa" aria-hidden="true">Aa</span><span id="msm-fs-label">{{ __('storefront.text_size') }}</span></div>
                                    <div class="sf-seg sf-seg--fs" role="radiogroup" aria-labelledby="msm-fs-label">
                                        @foreach ($sfSizes as $step => $label)
                                            <label class="sf-seg__s" title="{{ $label }}"><input class="sf-drawer__fs-in" type="radio" name="sf-fs" value="{{ $step }}" data-fs-radio aria-label="{{ $label }}" @checked($step === 'm')><span aria-hidden="true">A</span></label>
                                        @endforeach
                                    </div>
                                </div>
