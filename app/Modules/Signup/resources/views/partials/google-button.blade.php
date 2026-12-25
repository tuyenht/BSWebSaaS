{{--
    The way to Google (board 1a, 1k) and the line between it and the other way: a plain form post, so it
    works with no script. $label: the button's words; $or: the words on the line; $describedBy: what the
    cursor on the button reads out too (the page then starts there).
--}}
<form method="post" action="{{ route('signup.google') }}" data-su-once>
    @csrf
    <button type="submit" class="su-btn su-btn--o" @isset($describedBy) autofocus aria-describedby="{{ $describedBy }}" @endisset>@include('signup::partials.google-mark')<span>{{ $label }}</span></button>
</form>
<div class="su-or">{{ $or }}</div>
