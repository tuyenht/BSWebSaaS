<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** What came of asking EmailChange::sendCode for a code mail. */
final readonly class EmailCodeSend
{
    public function __construct(
        /** EmailChange::SENT, WAIT, CAPPED or GONE */
        public string $result,
        /** CAPPED only: seconds until every full hourly cap has lifted, at least one */
        public int $retryIn = 0,
        /** CAPPED only: a code of the current step was mailed, usable or not */
        public bool $codeMailed = false,
        /** CAPPED only: a code of the current step was mailed and wrong tries have not used it up */
        public bool $codeStands = false,
    ) {}
}
