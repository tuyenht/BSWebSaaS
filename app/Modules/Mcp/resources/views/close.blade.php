{{-- «Đóng»: closes the tab where the browser lets a page do that, and says what to do where it does not.
     After a choice it takes the focus (close-script, $focus), so a keyboard or a screen reader starts at the
     end of the task; a screen that opens with it leaves the focus alone.
     $reason: the id of the box that says why, read out with the button. --}}
<button type="button" id="mc-close" class="auth-submit auth-submit--secondary" @isset($reason) aria-describedby="{{ $reason }}" @endisset><span>{{ __('mcp.close') }}</span></button>
