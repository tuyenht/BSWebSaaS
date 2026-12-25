{{--
    The background bot check of the sign-in page and the password-reset request: nothing to see, nothing to wait
    for. resources/js/page-check.js (loaded by app.js when this field is on the page) asks the address in
    data-bs-check for a challenge, solves it in a worker and leaves the answer here, so it goes out with the next
    send. Sent without an answer, the page works the same: the server only counts it (SignInBotCheck).
--}}
<input type="hidden" wire:model="botCheck" data-bs-check="{{ \App\Modules\Admin\Support\SignInBotCheck::ADDRESS }}">
