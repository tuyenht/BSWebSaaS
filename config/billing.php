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
    | support channel is set (config/support.php), since every button leads there while customers cannot pay
    | by themselves; staff can take an order, confirm its payment and issue its invoice.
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

];
