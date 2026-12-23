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
        /** CAPPED only: a code of the current step was mailed and not burned by wrong tries */
        public bool $codeStands = false,
    ) {}
}
