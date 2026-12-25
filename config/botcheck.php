<?php

return [
    // Which background check the public forms, the sign-in and the reset request ask for
    // (Shared\Contracts\BotChallenge): `altcha` (proof of work, solved by the visitor's browser),
    // `turnstile` (nothing beyond the Turnstile box where it is drawn today) or `off`. Its answers are
    // only counted (Shared\Support\BotCheck\BotCheckGauge): no visitor is refused because of them.
    'driver' => 'altcha',

    // The work asked of a browser: PBKDF2/SHA-256 rounds per try, and how many tries. The server picks
    // the winning try at random between the two ends, so the time has a ceiling: about 0.2 to 0.6 s on
    // an ordinary computer, up to about 3 s on a machine eight times slower.
    'cost' => 5000,
    'tries' => ['min' => 100, 'max' => 250],

    // Seconds a challenge may be used for, by scope.
    'life' => ['contact' => 300, 'login' => 120],
];
