{{--
    «Đăng ký lại từ đầu» under the forms of step 2 (board 2a–2c, 2e, 2g–2i): drops this sign-up and opens step 1
    empty. A plain form post, so it works with no script; it carries the sign-up it was drawn for ($formKey).
--}}
<form method="post" action="{{ route('signup.restart') }}" class="su-lnks su-rst">
    @csrf
    <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupController::FORM_KEY }}" value="{{ $formKey }}">
    <span id="su-rst">{{ __('signup.page.restart.why') }}</span>
    <button type="submit" class="su-lk" aria-describedby="su-rst">{{ __('signup.page.restart.go') }}</button>
</form>
