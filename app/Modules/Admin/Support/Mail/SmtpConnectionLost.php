<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use RuntimeException;

/**
 * The server gave no answer to the greeting, or no time was left to greet it (TimedSmtpTransport). Not one of the mailer's own exceptions on
 * purpose: after one of those it greets the same silent server a second time, in the older way.
 */
final class SmtpConnectionLost extends RuntimeException {}
