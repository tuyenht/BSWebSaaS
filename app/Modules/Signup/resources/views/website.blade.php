{{--
    Step 3 «Website đầu tiên» (board 3b, the free trial's three steps): «Tên website», «Lĩnh vực» (the
    kinds of website the platform makes, SiteWizard::types()) and «Địa chỉ xem thử». The address name
    is suggested from the website's name until the person edits it, and checked a moment after the
    typing stops (signup.js asks SignupWebsiteController::address); without a script the form still
    works and the address is checked when it is sent. «Tạo website» makes the account and starts the
    website (SignupWebsiteController::complete); step 4 then shows its progress.

    Drawn again on step 4 ($again) for an account that has no website yet («Tạo website đầu tiên», «Sửa tên
    hoặc địa chỉ trước khi tạo»), filled in from its last run ($given) when there was one; it is then sent
    to «Thử lại» (SignupWebsiteController::retry).

    Not drawn until the owner designs them (the board has them, the platform does not yet): «Giao diện
    mẫu» (no sample designs to copy), the suggested addresses after «đã có website khác dùng», «Quay
    lại» (a proved sign-up cannot go back without a new code), and the «GÓI ĐÃ CHỌN» side panel.
--}}
@extends('signup::layout', ['title' => __('signup.page.website.title')])

@section('card')
@php
    $again ??= false;
    $given ??= null;
    $bad = ['name' => $errors->has('name'), 'type' => $errors->has('type'), 'slug' => $errors->has('slug')];
    $first = array_search(true, $bad, true);
    $typeValue = (string) old('type', $given['type'] ?? (count($types) === 1 ? $types[0]['key'] : ''));
@endphp
<form method="post" action="{{ route($again ? 'signup.retry' : 'signup.website') }}" novalidate data-su-once>
    @csrf
    @if ($again)
        <input type="hidden" name="{{ \App\Modules\Signup\Http\Controllers\SignupWebsiteController::EDITING }}" value="1">
        @if (($given['template'] ?? null) !== null)
            <input type="hidden" name="template" value="{{ old('template', $given['template']) }}">
        @endif
    @endif
    @include('signup::partials.steps', ['current' => 3])
    <h1 class="su-h">{{ __('signup.page.website.title') }}</h1>
    <p class="su-ld">{{ __('signup.page.website.lead') }}</p>

    @if ($errors->has('form'))
        <div class="su-al su-al--bad" role="alert">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ \App\Modules\Signup\Http\Controllers\SignupController::withSupport($errors->first('form')) }}</span></div>
    @endif

    <label class="su-fl" for="su-site-name">{{ __('signup.page.website.name') }}</label>
    <div @class(['su-in', 'bad' => $bad['name']])>
        <input id="su-site-name" name="name" type="text" maxlength="120" required value="{{ old('name', $given['name'] ?? '') }}" data-su-site-name
            aria-describedby="{{ trim('su-site-name-hint '.($bad['name'] ? 'su-site-name-err' : '')) }}"
            @if ($bad['name']) aria-invalid="true" @endif @if ($first === 'name') autofocus @endif>
    </div>
    <p class="su-hint" id="su-site-name-hint">{{ __('signup.page.website.name_hint') }}</p>
    @error('name')<p class="su-err" id="su-site-name-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    <label class="su-fl" for="su-type">{{ __('signup.page.website.type') }}</label>
    <div @class(['su-sel', 'bad' => $bad['type']])>
        <select id="su-type" name="type" required
            @if ($bad['type']) aria-invalid="true" aria-describedby="su-type-err" @endif @if ($first === 'type') autofocus @endif>
            @if (count($types) !== 1)
                <option value="">{{ __('signup.page.website.type_pick') }}</option>
            @endif
            @foreach ($types as $type)
                <option value="{{ $type['key'] }}" @selected($typeValue === $type['key'])>{{ $type['name'] }}</option>
            @endforeach
        </select>
    </div>
    @error('type')<p class="su-err" id="su-type-err">@include('signup::partials.icon', ['name' => 'alert'])<span>{{ $message }}</span></p>@enderror

    @include('signup::partials.address', ['value' => (string) old('slug', $given['slug'] ?? ''), 'bad' => $bad['slug'], 'focus' => $first === 'slug'])

    <div class="su-go"><button type="submit" class="su-btn su-btn--f">{{ __('signup.page.website.submit') }}</button></div>
</form>
@endsection
