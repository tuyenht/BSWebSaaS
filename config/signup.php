<?php

/*
|--------------------------------------------------------------------------
| Customer sign-up
|--------------------------------------------------------------------------
|
| enabled — the one switch that opens sign-up on the host set in tenancy.signup_host. Off by
| default: every sign-up address answers "not found" until it is turned on.
|
| store — the cache store that holds a sign-up waiting for its email code and the sign-up
| throttles. It must be shared by every worker and must not evict entries early; blank = the
| default cache store.
|
| per_ip_per_hour — how many sign-ups one network address may start in an hour. The other limits
| (code life, resend wait, mails per day, wrong codes before the lock) are fixed in code
| (App\Modules\Signup\Support\PendingSignups): they are the signed rules of the sign-up board.
*/

return [

    'enabled' => (bool) env('SIGNUP_ENABLED', false),

    'store' => env('SIGNUP_CACHE_STORE') ?: null,

    'per_ip_per_hour' => (int) env('SIGNUP_PER_IP_PER_HOUR', 10),

];
