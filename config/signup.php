<?php

/*
|--------------------------------------------------------------------------
| Customer sign-up
|--------------------------------------------------------------------------
|
| enabled — the one switch that opens sign-up on the host set in tenancy.signup_host. Off by
| default: every sign-up address answers "not found" until it is turned on. The page that reports a
| free-trial website is not part of it: it is served whenever the host is set and its bot check can be
| passed (services.turnstile has its keys); without them no website links to it either.
|
| store — the cache store that holds a sign-up waiting for its email code and the sign-up
| throttles. It must be shared by every worker and must not evict entries early; blank = the
| default cache store.
|
| per_ip_per_hour — how many sign-ups one network address may start in an hour.
| mails_per_ip_per_hour — how many codes may be mailed for requests from one network address in an
| hour (first codes and resends together). The other limits (code life, resend wait, mails per
| day, wrong codes before the lock, checks per code) are fixed in code
| (App\Modules\Signup\Support\PendingSignups): they are the signed rules of the sign-up board.
|
| mail_alert_per_hour — how many codes mailed in a one-hour window, all networks together, are reported
| as an error: the staff get a notice the first time in 24 hours, later windows are counted in the
| morning summary. 0 or blank = never. Nothing is refused: the codes share the outbox of the sign-in codes and
| password links of every website, so someone should look.
|
| trial_ad — the platform's ad block on free-trial websites, from the trial's ad day on. enabled is its
| switch; url is where its button leads, a full http(s) address (anything else = no block). Blank = the
| sign-up page of the sign-up host while sign-up is open, else no block.
|
| report — the limits of the abuse reports about free-trial websites: how many reports one network address
| may send in an hour; how many reports about one website are kept in a day (high on purpose, it only
| stops a flood); and how many of them are mailed one by one in a day, to the support e-mail staff set on the
| console (Cài đặt › Thông tin), else to support.mailbox, else to the platform's own sender address
| (PlatformBrand::helpMailbox()): the others, and those
| whose mail failed, are told in one mail the next morning (abuse-reports:digest).
| A day is a calendar day in monitoring.timezone.
|
| posts_per_ip_per_minute — how many sign-up form posts (any step) one network address may send in a
| minute, counted before the bot check: what keeps a flood off Cloudflare and off the code checks.
|
| terms_version — the version of the terms of service and the privacy policy a new customer
| accepts with the tick on step 1 (kept on the account with the time it was accepted). Change it
| whenever the published texts change.
|
| sign_in_url, password_reset_url — where «Đăng nhập» and «lấy lại mật khẩu» on the sign-up pages
| lead: a full http(s) address. Blank or anything else (a path, another scheme) = the words are shown
| without a link.
|
| support_phone, support_url — «Gọi hỗ trợ» and «Gửi yêu cầu hỗ trợ» on the page that says a new
| website could not be made yet (step 4c). support_url must be a full http(s) address and the phone
| must hold digits; blank or anything else = that link is not shown there. The phone is also what
| «gọi hỗ trợ» calls in the messages of steps 1 and 2 about the bot check and the network's hourly
| limit; with none, those words stay, without a link.
*/

return [

    'enabled' => (bool) env('SIGNUP_ENABLED', false),

    'store' => env('SIGNUP_CACHE_STORE') ?: null,

    'per_ip_per_hour' => (int) env('SIGNUP_PER_IP_PER_HOUR', 10),

    'mails_per_ip_per_hour' => (int) env('SIGNUP_MAILS_PER_IP_PER_HOUR', 20),

    'mail_alert_per_hour' => (int) env('SIGNUP_MAIL_ALERT_PER_HOUR', 100),

    'posts_per_ip_per_minute' => (int) env('SIGNUP_POSTS_PER_IP_PER_MINUTE', 20),

    'terms_version' => env('SIGNUP_TERMS_VERSION', '1'),

    'sign_in_url' => env('SIGNUP_SIGN_IN_URL') ?: null,

    'password_reset_url' => env('SIGNUP_PASSWORD_RESET_URL') ?: null,

    'support_phone' => env('SIGNUP_SUPPORT_PHONE') ?: null,

    'support_url' => env('SIGNUP_SUPPORT_URL') ?: null,

    'report' => [
        'per_ip_per_hour' => (int) env('SIGNUP_REPORTS_PER_IP_PER_HOUR', 5),
        'per_website_per_day' => (int) env('SIGNUP_REPORTS_PER_WEBSITE_PER_DAY', 1000),
        'mails_per_website_per_day' => (int) env('SIGNUP_REPORT_MAILS_PER_WEBSITE_PER_DAY', 10),
    ],

    'trial_ad' => [
        'enabled' => (bool) env('SIGNUP_TRIAL_AD_ENABLED', true),
        'url' => env('SIGNUP_TRIAL_AD_URL') ?: null,
    ],

];
