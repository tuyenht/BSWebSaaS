{{-- Text size («Cỡ chữ»): a disclosure button (aria-expanded + aria-controls; no aria-haspopup,
     whose values name a menu, listbox, tree, grid or dialog, and this list is a radiogroup).
     The head script opens the list and moves through it (arrow keys pick, Esc closes and
     gives focus back) and marks the stored level. --}}
<div class="auth-fs">
    <button type="button" class="auth-fs-btn" aria-expanded="false" aria-controls="auth-fs-pop"><b aria-hidden="true">Aa</b><span>{{ __('auth.text_size') }}</span></button>
    <div class="auth-fs-pop" id="auth-fs-pop" role="radiogroup" aria-label="{{ __('auth.text_size') }}" hidden>
        <p>{{ __('auth.text_size_hint') }}</p>
        @foreach (\App\Modules\Admin\Theme\AdminChromeResolver::FIELDS['text_size'] as $size)
            <button type="button" role="radio" class="auth-fs-opt" data-size="{{ $size }}" aria-checked="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}"><span>{{ __('admin.account.fs_'.$size) }}</span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M10 15.172l9.192-9.193 1.415 1.414L10 18l-6.364-6.364 1.414-1.414z"/></svg></button>
        @endforeach
    </div>
</div>
