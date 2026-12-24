<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trial claim keys
    |--------------------------------------------------------------------------
    |
    | One free trial per person: trial_claims stores an HMAC of each email or phone that started a
    | trial, never the value (Billing\Support\TrialClaims). The key is used for nothing else: never
    | APP_KEY, never the password pepper (both are refused). `base64:` and 32 random bytes encoded,
    | or a string of at least 32 bytes. Its version is stored with every claim.
    |
    | Rotating: move the current key and its version to TRIAL_CLAIM_PREVIOUS_KEY and
    | TRIAL_CLAIM_PREVIOUS_KEY_VERSION, set a new TRIAL_CLAIM_KEY with the next version. Lookups run
    | under both, new claims are written under the new one. A stored claim cannot be re-keyed (the
    | value is not stored), so the previous key stays as long as its claims must count; dropping it
    | frees those people to start another trial. `php artisan billing:trial-claim-keys` lists the
    | claims per key version and fails on claims under a key that is no longer set. The previous key
    | must differ from the current one in version and in value (refused otherwise).
    |
    */

    'trial_claim_keys' => [
        'current' => [
            'version' => (int) env('TRIAL_CLAIM_KEY_VERSION', 1),
            'key' => env('TRIAL_CLAIM_KEY', ''),
        ],
        'previous' => [
            'version' => (int) env('TRIAL_CLAIM_PREVIOUS_KEY_VERSION', 0),
            'key' => env('TRIAL_CLAIM_PREVIOUS_KEY', ''),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Past due days
    |--------------------------------------------------------------------------
    |
    | How many days after its period ended the customer of a website's plan has to pay its renewal: the day
    | they are told the plan ends (Billing\Actions\RollPeriod). It is promised when the plan falls past due
    | and kept on the subscription: a new number here reaches only the promises made after it, never a day
    | already told. The day moves later only when its reminder goes out late, and is taken back when the
    | customer cannot pay from that day on; they are promised a new one once they can.
    |
    | An unpaid plan ends some days after the day told, once staff have had the time to confirm a transfer
    | made before it (RollPeriod::STAFF_DAYS, 7); the mails do not mention these days. The two together stay
    | under 28 days, the shortest month, so a plan payable from the start never owes two periods. Fixed here,
    | changed by a reviewed change only: it is a rule of the platform, not a setting.
    |
    */

    'past_due_days' => 14,

    /*
    |--------------------------------------------------------------------------
    | Public price page
    |--------------------------------------------------------------------------
    |
    | enabled — the one switch of the public price page on the platform's host (/bang-gia, /en/pricing).
    | Off by default: both addresses then answer "not found", kept out of search engines, with the words
    | «Bảng giá đang được cập nhật». What the page shows is the sales catalog alone.
    |
    | Before it is switched on: the catalog's plans, prices and approved texts are the ones to sell; a
    | support channel is set and not left blank on the console (Cài đặt › Thông tin, else config/support.php),
    | since every button leads there while customers cannot pay by themselves, and a plan has none without it; staff can take an order, confirm its payment and issue its invoice.
    |
    | «Chọn gói», «upgrades apply at once» and the "in stock" told to search engines wait for the platform
    | switch billing.checkout_enabled (Billing\Support\CheckoutSwitch) and, for the button, for sign-up
    | (config/signup.php) to be open. Before that switch is turned on: sign-up keeps the plan and the period
    | the button carries (?goi=&ky=), and the customer's own screens can pay for a plan, upgrade it and add a
    | feature.
    |
    */

    'price_page' => [
        'enabled' => (bool) env('PRICE_PAGE_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Promotions
    |--------------------------------------------------------------------------
    |
    | The platform's own promotions on what it sells (Billing\Actions\SubmitPromotion). Percents are in basis
    | points (5000 = 50 %).
    |
    | - approval_over_bp, approval_over_budget_vnd: a promotion with a benefit of more than this percent (an
    |   amount counts as ceiling_bp, the most it can take off), with a budget above this amount, or with no
    |   budget waits for a super admin who neither created nor submitted it, nor last set its terms. One at
    |   exactly these numbers runs at once.
    | - ceiling_bp: the most a discount may take off without a legal basis on file. A percent above it is
    |   approved only with that basis written down. Above approval_over_bp, every amount waits too.
    |   A running promotion follows today's number: a percent without a legal basis on file, and every amount,
    |   never passes this percent of what it is taken off, whoever approved it. A percent with a legal basis
    |   does not follow it. Lowering approval_over_bp changes no running percent (it says who approves at
    |   submission); an amount that needed no approval never passes it either, so raising the ceiling does
    |   not widen one.
    | - code_attempts, code_window_seconds: how many codes that do not work may be typed within how long.
    |
    | A number missing here reads as 0, the strict side: every promotion then waits, and a discount held to
    | the number gives nothing. Fixed here, changed by a reviewed change only: these are rules of the platform,
    | not settings.
    |
    */

    'promotions' => [
        'approval_over_bp' => 5000,
        'approval_over_budget_vnd' => 50_000_000,
        'ceiling_bp' => 5000,
        'code_attempts' => 10,
        'code_window_seconds' => 900,
    ],

];
