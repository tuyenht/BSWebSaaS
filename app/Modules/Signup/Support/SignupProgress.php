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
 * - failed: with a reason (FINAL_REASONS cannot change by trying again; RETRYABLE may).
 *
 * Only real steps are reported: the board's separate lines (sample design, sample pages, HTTPS) do not
 * exist as steps yet. The record also keeps what step 3 asked for (`input`), so a retry makes the same
 * website. Every call names the customer; nothing is kept between calls (Octane).
 */
final readonly class SignupProgress
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    public const int HOURS = 24;

    /** Failures a new run may get past: an unexpected error, or a trial claim that could not be checked. */
    public const array RETRYABLE = ['error', 'unchecked'];

    /**
     * @param  array{name: string, hostname: string, type: string, template: string|null, locale: string, user: int}  $input
     */
    public function queue(string $customer, array $input): void
    {
        $this->write($customer, ['state' => self::QUEUED, 'reason' => null, 'site' => null, 'hostname' => $input['hostname'], 'input' => $input]);
    }

    public function running(string $customer): void
    {
        $this->write($customer, ['state' => self::RUNNING, 'reason' => null]);
    }

    public function ready(string $customer, string $site, string $hostname): void
    {
        $this->write($customer, ['state' => self::READY, 'reason' => null, 'site' => $site, 'hostname' => $hostname]);
    }

    public function failed(string $customer, string $reason): void
    {
        $this->write($customer, ['state' => self::FAILED, 'reason' => $reason]);
    }

    /**
     * @return array{state: string, reason: string|null, site: string|null, hostname: string|null, input: array<mixed>}|null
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
        ];
    }

    /**
     * What step 3 asked for, as queue() kept it; null when the record is gone or never had it.
     *
     * @return array{name: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null
     */
    public function input(string $customer): ?array
    {
        $input = $this->get($customer)['input'] ?? [];
        if (! is_string($input['name'] ?? null) || ! is_string($input['hostname'] ?? null) || ! is_int($input['user'] ?? null)) {
            return null;
        }

        return [
            'name' => $input['name'],
            'hostname' => $input['hostname'],
            'type' => Cast::string($input['type'] ?? null),
            'template' => is_string($input['template'] ?? null) ? $input['template'] : null,
            'locale' => Cast::string($input['locale'] ?? null) ?: 'vi',
            'user' => $input['user'],
        ];
    }

    /** @param  array<string, mixed>  $changes */
    private function write(string $customer, array $changes): void
    {
        $record = $this->get($customer) ?? ['state' => self::QUEUED, 'reason' => null, 'site' => null, 'hostname' => null, 'input' => []];
        SignupStore::repository()->put($this->key($customer), array_replace($record, $changes), now()->addHours(self::HOURS));
    }

    private function key(string $customer): string
    {
        return 'signup:progress:'.$customer;
    }
}
