{{--
    Step 4, the first website being made (board 4a «Đang tạo website», 4b «Website đã sẵn sàng», 4c
    «Chưa tạo xong website»), drawn for the state of its run ($state: queued, running, ready, failed,
    or unknown when there is no website and no run to tell of: SignupStage). While it runs, signup.js asks this same address for the state
    (JSON) until it changes, with no time limit, then draws the page again; without a script the page
    offers to load it again.

    4c says why in plain words ($reason) and offers «Thử lại» only for a failure a new run may get
    past (SignupProgress::RETRYABLE): with what step 3 asked for, and the address field when the
    address was taken meanwhile. Once a website was made, «Thử lại» sends no field ($fields false): the new
    run finishes that one under its own name and address. «Gọi hỗ trợ» and «Gửi yêu cầu hỗ trợ» show when their settings are set.

    4k: «Mở trang quản trị» was refused for an account made with Google ($unopened), which has no password: its
    way in is «Đăng nhập bằng Google» on the website's own sign-in page. Any other account gets the message on 4b.

    Two failures have a card of their own, with the account's email in the header: 4d, the email had a
    trial website elsewhere meanwhile, and 4h, the account no longer manages the website.

    A person who came back ($back) before the website was ever opened gets 4e (being made), 4f (not finished:
    «Tạo lại website», and «Sửa tên hoặc địa chỉ trước khi tạo» while both can still change, $editable) and
    4g (no website yet). 4d to 4h carry the account's email and «Đăng xuất» in the header.

    Not here yet, as it has no address to lead to: 4d's «Chọn gói trả phí cho website này».
--}}
@php
    $retryable ??= false;
    // 4f: a returning person's run that failed for no reason of theirs
    $unfinished = $back && $state === 'failed' && $reason === 'error';
    $title = match ($state) {
        'queued', 'running' => isset($input['name']) ? __('signup.page.progress.making', ['name' => $input['name']]) : __('signup.page.progress.making_plain'),
        'ready' => __($unopened ? 'signup.page.progress.unopened' : 'signup.page.progress.ready'),
        'failed' => match ($reason) {
            'trial_used' => __('signup.page.progress.failed_trial'),
            'account_gone' => __('signup.page.progress.failed_access'),
            default => __($unfinished ? 'signup.page.progress.back_failed' : 'signup.page.progress.failed'),
        },
        default => __('signup.page.progress.none'),
    };
@endphp
@extends('signup::layout', ['title' => $title])

@section('card')
@if (in_array($state, ['queued', 'running'], true))
    <div data-su-poll="{{ route('signup.progress') }}" data-state="{{ $state }}">
        <h1 class="su-h" id="su-progress-h">{{ $title }}</h1>
        <p class="su-ld">{{ __($back ? 'signup.page.progress.back_lead' : 'signup.page.progress.lead') }}</p>
        <div class="su-prog" role="progressbar" aria-labelledby="su-progress-h"><i></i></div>
        @if ($hostname !== null)
            <p class="su-dnl" role="status">@include('signup::partials.icon', ['name' => 'loader'])<span>{{ __('signup.page.progress.preparing', ['host' => $hostname]) }}</span></p>
        @endif
        <p class="su-hint" role="status" data-su-offline data-text="{{ __('signup.page.progress.offline') }}"></p>
        <noscript><p class="su-hint"><a class="su-lk" href="{{ route('signup.progress') }}">{{ __('signup.page.progress.reload') }}</a></p></noscript>
    </div>
@elseif ($unopened)
    <h1 class="su-h">{{ $title }}</h1>
    <div class="su-al su-al--warn" id="su-g-why" role="status">@include('signup::partials.icon', ['name' => 'info'])<span>{{ __('signup.handoff.google') }}</span></div>
    <a class="su-btn su-btn--f" href="{{ $signInAt }}" autofocus aria-describedby="su-g-why">@include('signup::partials.google-mark', ['plain' => true])<span>{{ __('signup.page.google.sign_in') }}</span></a>
@elseif ($state === 'ready')
    @php
        $host = '<a class="su-lk" href="https://'.e($hostname).'" target="_blank" rel="noopener">'.e($hostname).'</a>';
    @endphp
    <h1 class="su-h">{{ $title }}</h1>
    <p class="su-ld">{!! $email !== null && $email !== ''
        ? __('signup.page.progress.ready_lead', ['host' => $host, 'email' => e($email)])
        : __('signup.page.progress.ready_lead_plain', ['host' => $host]) !!}</p>
    @if ($errors->has('form'))
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $errors->first('form') }}</span></div>
    @elseif ($notice === 'handoff_refused')
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ __('signup.handoff.invalid') }}</span></div>
    @endif
    <div class="su-al su-al--inf">@include('signup::partials.icon', ['name' => 'lightbulb'])<span>{{ __('signup.page.progress.first_steps') }}</span></div>
    @if ($handoff)
        <form method="post" action="{{ route('signup.handoff') }}" data-su-once>
            @csrf
            <button type="submit" class="su-btn su-btn--f">{{ __('signup.page.progress.open_admin') }}</button>
        </form>
    @else
        <a class="su-btn su-btn--f" href="{{ $signInAt }}">{{ __('signup.page.progress.open_admin') }}</a>
    @endif
@else
    @php
        $why = match ($reason) {
            'address' => __('signup.page.progress.reason.address', ['host' => $input['hostname'] ?? $hostname ?? '']),
            'over_limit', 'unchecked', 'paused', 'trial_used', 'account_gone' => __('signup.page.progress.reason.'.$reason),
            default => __($unfinished ? 'signup.page.progress.back_error' : 'signup.page.progress.reason.error'),
        };
        $fieldError = $errors->first('name') ?: $errors->first('type');
        $showAddress = $retryable && $fields && ($reason === 'address' || $errors->has('slug'));
    @endphp
    <h1 class="su-h">{{ $title }}</h1>
    @if ($none)
        <p class="su-ld">{{ __('signup.page.progress.none_lead') }}</p>
    @elseif ($unfinished && isset($input['name'], $input['hostname']))
        <p class="su-ld">{{ __('signup.page.progress.back_site', ['name' => $input['name'], 'host' => $input['hostname']]) }}</p>
    @endif
    @if ($errors->has('form'))
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $errors->first('form') }}</span></div>
    @elseif ($notice === 'throttled' || $notice === 'refused')
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ __('signup.page.progress.notice.'.$notice) }}</span></div>
    @endif
    @if ($none)
        <a class="su-btn su-btn--f" href="{{ route('signup.progress', [\App\Modules\Signup\Http\Controllers\SignupWebsiteController::EDITING => 1]) }}">{{ __('signup.page.progress.make_first') }}</a>
    @elseif ($reason === 'trial_used')
        <div class="su-al su-al--inf" role="alert">@include('signup::partials.icon', ['name' => 'info'])<span>{{ $why }}</span></div>
        @if ($otherAccount)
            <form method="post" action="{{ route('signup.leave') }}">
                @csrf
                <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupWebsiteController::OTHER_ACCOUNT }}" value="1">
                <button type="submit" class="su-btn su-btn--o">{{ __('signup.page.progress.other_account') }}</button>
            </form>
        @endif
    @elseif ($reason === 'account_gone')
        <div class="su-al su-al--warn" role="alert">@include('signup::partials.icon', ['name' => 'lock'])<span>{{ $why }}</span></div>
    @else
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $why }}</span></div>
    @endif

    @if ($retryable)
        <form method="post" action="{{ route('signup.retry') }}" novalidate data-su-once>
            @csrf
            @if ($fields)
                <input type="hidden" name="name" value="{{ old('name', $input['name']) }}">
                <input type="hidden" name="type" value="{{ old('type', $input['type']) }}">
                @if ($input['template'] !== null)
                    <input type="hidden" name="template" value="{{ old('template', $input['template']) }}">
                @endif
            @endif
            @if ($fieldError !== '')
                <p class="su-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $fieldError }}</span></p>
            @endif
            @if ($showAddress)
                @include('signup::partials.address', ['value' => (string) old('slug', $input['slug']), 'bad' => $errors->has('slug') || $reason === 'address', 'focus' => true])
            @elseif ($fields)
                <input type="hidden" name="slug" value="{{ old('slug', $input['slug']) }}">
            @endif
            <div class="su-go"><button type="submit" class="su-btn su-btn--f">{{ __($unfinished ? 'signup.page.progress.make_again' : 'signup.page.progress.retry') }}</button></div>
        </form>
        @if ($unfinished && $editable)
            <div class="su-lnks"><a class="su-lk" href="{{ route('signup.progress', [\App\Modules\Signup\Http\Controllers\SignupWebsiteController::EDITING => 1]) }}">{{ __('signup.page.progress.edit_first') }}</a></div>
        @endif
    @endif

    @if ($supportTel !== null || $supportUrl !== null)
        <div class="su-lnks">
            @if ($supportTel !== null)
                <a class="su-lk" href="{{ $supportTel }}">{{ __('signup.page.progress.call_support') }}</a>
            @endif
            @if ($supportUrl !== null)
                <a class="su-lk" href="{{ $supportUrl }}">{{ __('signup.page.progress.support_request') }}</a>
            @endif
        </div>
    @endif
@endif
@endsection
