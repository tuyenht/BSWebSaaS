{{--
    «Nhờ cấp quyền» (design board 25): the one ask-for-access button of every no-permission page — the 403
    page and a screen's own no-permission card draw this same partial. $ask = AdminErrorPages::accessRequest()
    · $whyId = the id of the line that says why no more requests go out today, when the page shows it.
--}}
@if ($ask['state'] === 'ready')
    {{-- a plain form: the request goes out without script, then the screen reads "Đã gửi yêu cầu" --}}
    <form method="post" action="{{ $ask['url'] }}" class="contents">
        @csrf
        <input type="hidden" name="screen" value="{{ $ask['screen'] }}">
        <input type="hidden" name="back" value="{{ $ask['back'] }}">
        <x-bs-admin::button type="submit" :title="__('errors.noperm.request_title', ['to' => $ask['to']])">
            <x-bs-admin::icon name="ri-hand-heart" class="size-4" /><span>{{ __('errors.noperm.request') }}</span>
        </x-bs-admin::button>
    </form>
@else
    {{-- sent or no more today: still focusable, its reason read with it, visibly off --}}
    <x-bs-admin::button aria-disabled="true" :aria-describedby="$whyId"
        :title="$ask['state'] === 'sent' ? __('errors.noperm.requested_title') : $ask['why']">
        <x-bs-admin::icon :name="$ask['state'] === 'sent' ? 'ri-check' : 'ri-hand-heart'" class="size-4" />
        <span>{{ $ask['state'] === 'sent' ? __('errors.noperm.requested') : __('errors.noperm.request') }}</span>
    </x-bs-admin::button>
@endif
