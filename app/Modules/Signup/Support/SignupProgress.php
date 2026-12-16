<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;

/**
 * How the first website of a customer made at sign-up is coming along, for step 4 of the sign-up board
 * (4a «Đang tạo website», 4b «Website đã sẵn sàng», 4c «Chưa tạo xong website»). A small record in the
 * sign-up store (SignupStore), keyed by the customer's ulid, kept 24 hours: a transient state needs no
 * table and no cleanup.
 *
 * - queued: the website job is waiting (written when the account is made, and by a retry);
 * - running: the job started;
 * - ready: the website is open, with its ulid and address;
 * - failed: with a reason (RETRYABLE ones a new run may get past while the customer has a website; with
 *   none, RetrySignupWebsite takes any failed run).
 *
 * Only real steps are reported: the board's separate lines (sample design, sample pages, HTTPS) do not
 * exist as steps yet. The record also keeps what step 3 asked for (`input`), which the retry form starts
 * from, and when it last changed (`at`), so a run that has been queued or running for STALE_MINUTES is
 * known to be lost (a job runs for a minute at most). Every call names the customer; nothing is kept
 * between calls (Octane).
 */
final readonly class SignupProgress
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    public const int HOURS = 24;

    /**
     * Failures a new run may get past: an unexpected error, or an address taken meanwhile (tried again with
     * a new one). A refused trial is not one: its website is paused, and a run never opens it again.
     */
    public const array RETRYABLE = ['error', 'address'];

    /** Queued or running this long without a change: the run is lost (a worker died, the queue lost it). */
    public const int STALE_MINUTES = 10;

    /**
     * @param  array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}  $input
     */
    public function queue(string $customer, array $input): void
    {
        $this->write($customer, ['state' => self::QUEUED, 'reason' => null, 'site' => null, 'hostname' => $input['hostname'], 'input' => $input]);
    }

    /**
     * A run that starts after another one ended ready leaves it ready (it ends ready again, or failed below).
     * A queue retry of a run that ended on a reason no retry can change (its website paused) leaves that too:
     * every new run is queued first, so only such a retry finds it.
     */
    public function running(string $customer): void
    {
        $record = $this->get($customer);
        if ($record !== null && ($record['state'] === self::READY
            || ($record['state'] === self::FAILED && ! in_array($record['reason'], self::RETRYABLE, true)))) {
            return;
        }
        $this->write($customer, ['state' => self::RUNNING, 'reason' => null]);
    }

    public function ready(string $customer, string $site, string $hostname): void
    {
        $this->write($customer, ['state' => self::READY, 'reason' => null, 'site' => $site, 'hostname' => $hostname]);
    }

    /**
     * A website reported ready stays so: a second run of the same sign-up failing after it changes nothing.
     * $overReady: the run itself closed the website (paused it, or found it closed), so the record must say
     * so even over ready.
     */
    public function failed(string $customer, string $reason, bool $overReady = false): void
    {
        if (! $overReady && $this->isReady($customer)) {
            return;
        }
        $this->write($customer, ['state' => self::FAILED, 'reason' => $reason]);
    }

    /**
     * @return array{state: string, reason: string|null, site: string|null, hostname: string|null, input: array<mixed>, at: int|null}|null
     */
    public function get(string $customer): ?array
    {
        $record = SignupStore::repository()->get($this->key($customer));
        if (! is_array($record) || ! is_string($record['state'] ?? null)) {
            return null;
        }

        return [
            'state' => $record['state'],
            'reason' => is_string($record['reason'] ?? null) ? $record['reason'] : null,
            'site' => is_string($record['site'] ?? null) ? $record['site'] : null,
            'hostname' => is_string($record['hostname'] ?? null) ? $record['hostname'] : null,
            'input' => is_array($record['input'] ?? null) ? $record['input'] : [],
            'at' => is_int($record['at'] ?? null) ? $record['at'] : null,
        ];
    }

    /** Whether the record says queued or running and has not changed for STALE_MINUTES. */
    public function stale(string $customer): bool
    {
        $record = $this->get($customer);

        return $record !== null && in_array($record['state'], [self::QUEUED, self::RUNNING], true)
            && ($record['at'] ?? 0) <= now()->subMinutes(self::STALE_MINUTES)->getTimestamp();
    }

    /**
     * What step 3 asked for, as queue() kept it; null when the record is gone or never had it.
     *
     * @return array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null
     */
    public function input(string $customer): ?array
    {
        $input = $this->get($customer)['input'] ?? [];
        if (! is_string($input['name'] ?? null) || ! is_string($input['hostname'] ?? null) || ! is_int($input['user'] ?? null)) {
            return null;
        }

        return [
            'name' => $input['name'],
            'slug' => is_string($input['slug'] ?? null) ? $input['slug'] : (strstr($input['hostname'], '.', true) ?: $input['hostname']),
            'hostname' => $input['hostname'],
            'type' => Cast::string($input['type'] ?? null),
            'template' => is_string($input['template'] ?? null) ? $input['template'] : null,
            'locale' => Cast::string($input['locale'] ?? null) ?: 'vi',
            'user' => $input['user'],
        ];
    }

    /** Forgets the record: the transaction that queued it rolled back, so there is nothing to report. */
    public function forget(string $customer): void
    {
        SignupStore::repository()->forget($this->key($customer));
    }

    /** @param  array<string, mixed>  $changes */
    private function write(string $customer, array $changes): void
    {
        $record = $this->get($customer) ?? ['state' => self::QUEUED, 'reason' => null, 'site' => null, 'hostname' => null, 'input' => []];
        SignupStore::repository()->put($this->key($customer), array_replace($record, $changes, ['at' => now()->getTimestamp()]), now()->addHours(self::HOURS));
    }

    private function isReady(string $customer): bool
    {
        return ($this->get($customer)['state'] ?? null) === self::READY;
    }

    private function key(string $customer): string
    {
        return 'signup:progress:'.$customer;
    }
}
