{{-- The bot check of a form, right above its button (board 1d), and under it why it did not pass (1e). --}}
@if ($turnstileKey !== null)
    <div class="cf-turnstile su-ts" data-sitekey="{{ $turnstileKey }}" data-appearance="interaction-only"></div>
@endif
@if ($errors->has('bot'))
    <p class="su-err" id="su-bot-err" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ \App\Modules\Signup\Http\Controllers\SignupController::withSupport($errors->first('bot')) }}</span></p>
@endif
