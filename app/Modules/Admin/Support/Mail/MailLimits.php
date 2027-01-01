<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

/**
 * How long a mail may wait for the server it leaves through, read by TenantMailer and kept by TimedSmtpTransport:
 * so long for one answer, and so long for the whole mail, the setting up of the outbox included (the lookup of a
 * website's own server, the renewal of a signed-in mailbox's access).
 *
 *  - In a page the whole stays under what a request may take (octane.max_execution_time, 30 s). Some mail servers
 *    let a caller wait 5 to 10 seconds before their first answer, so one answer may take ten.
 *  - In a job the whole stays under the time the queue gives a mail (60 s, config/horizon.php). One answer may take
 *    longer there.
 *
 * The server's word that it took the mail may take all that is left of the whole, in both: a mail given up at that
 * moment may have been taken, and the next try would send it twice.
 */
final readonly class MailLimits
{
    public const float PAGE_ANSWER = 10.0;

    public const float PAGE_WHOLE = 25.0;

    public const float JOB_ANSWER = 25.0;

    public const float JOB_WHOLE = 50.0;

    /**
     * How long a test mail's place among the long waits (WaitingPlaces) is held at most, when the request is cut
     * off before it gives it back: past the longest a request may run, a slow lookup of the server's name included.
     */
    public const int PLACE_SECONDS = 60;

    private function __construct(public float $answer, public float $whole) {}

    /** Those of the program that runs: a queue worker and a command have no visitor waiting for them. */
    public static function here(): self
    {
        return app()->runningInConsole() ? self::job() : self::page();
    }

    public static function page(): self
    {
        return new self(self::PAGE_ANSWER, self::PAGE_WHOLE);
    }

    public static function job(): self
    {
        return new self(self::JOB_ANSWER, self::JOB_WHOLE);
    }
}
