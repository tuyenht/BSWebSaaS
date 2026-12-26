<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * The runs that make further, paid websites, kept in the cache for HOURS after their last change: a passing
 * state needs no table. One record per run, and per customer the run it started last (`current`): a run that
 * is no longer its customer's current one makes nothing more. A record says whose it is (the customer), the
 * code of the website it makes (so a new press after a failure goes on with that website, and no other
 * website is ever taken for it), its address, and a keyed digest of what was asked for (to know the same
 * press again). The website whose look was asked for is kept too (its code and its name then), with whether
 * the new one does not have that look (PaidWebsiteRun::$lookMissed); the last run of each website is found by
 * the website's code, so that a new press for it goes on with the look too. The invoice details are never in it.
 *
 * @phpstan-type Run array{run: string, customer: string, site: string, hostname: string, asked: string, state: string, order: string|null, reason: string|null, look_from: string, look: string|null, look_missed: bool, trial: bool, unfinished: bool, at: int}
 */
final readonly class PaidWebsiteRuns
{
    public const int HOURS = 24;

    /** Under way this long without a change: the run is lost (a job runs for a minute at most, three times). */
    public const int STALE_MINUTES = 10;

    /**
     * @param  string  $lookFrom  the code of the website whose look was asked for, or ''
     * @param  string|null  $look  its name
     * @param  bool  $missed  an earlier run of this website could not copy it
     * @param  bool  $trial  it makes a free trial, with no order
     * @param  bool  $unfinished  its website is there, left by a trial, and is not known to be set up: kept from run to
     *                            run, whatever kind the next one is, until whole() or one is done
     */
    public function start(string $run, string $customer, string $site, string $hostname, string $asked, string $lookFrom = '', ?string $look = null, bool $missed = false, bool $trial = false, bool $unfinished = false): void
    {
        $this->write(['run' => $run, 'customer' => $customer, 'site' => $site, 'hostname' => $hostname, 'asked' => $asked,
            'state' => PaidWebsiteRun::WAITING, 'order' => null, 'reason' => null, 'look_from' => $lookFrom, 'look' => $look, 'look_missed' => $missed, 'trial' => $trial, 'unfinished' => $unfinished, 'at' => 0]);
        $this->store()->put(self::customerKey($customer), $run, now()->addHours(self::HOURS));
        $this->store()->put(self::siteKey($site), $run, now()->addHours(self::HOURS));
    }

    /**
     * What started run $run rolled back: the customer's current run is again $before, and the last one of
     * website $site $beforeOfSite (null: none).
     */
    public function undo(string $customer, string $site, string $run, ?string $before, ?string $beforeOfSite): void
    {
        foreach ([self::customerKey($customer) => $before, self::siteKey($site) => $beforeOfSite] as $key => $was) {
            if ($this->store()->get($key) === $run) {
                $was === null ? $this->store()->forget($key) : $this->store()->put($key, $was, now()->addHours(self::HOURS));
            }
        }
        $this->store()->forget(self::runKey($run));
    }

    /** @return Run|null */
    public function current(string $customer): ?array
    {
        $run = $this->store()->get(self::customerKey($customer));

        return is_string($run) ? $this->find($run) : null;
    }

    /**
     * The last run that was to make the website with code $site, whatever its customer pressed since.
     *
     * @return Run|null
     */
    public function ofSite(string $site): ?array
    {
        $run = $this->store()->get(self::siteKey($site));

        return is_string($run) ? $this->find($run) : null;
    }

    /** @return Run|null */
    public function find(string $run): ?array
    {
        $r = $this->store()->get(self::runKey($run));
        if (! is_array($r) || ! is_string($r['run'] ?? null) || ! is_string($r['customer'] ?? null) || ! is_string($r['site'] ?? null)
            || ! is_string($r['hostname'] ?? null) || ! is_string($r['state'] ?? null)) {
            return null;
        }

        return [
            'run' => $r['run'], 'customer' => $r['customer'], 'site' => $r['site'], 'hostname' => $r['hostname'],
            'asked' => Cast::string($r['asked'] ?? null), 'state' => $r['state'],
            'order' => is_string($r['order'] ?? null) ? $r['order'] : null,
            'reason' => is_string($r['reason'] ?? null) ? $r['reason'] : null,
            'look_from' => is_string($r['look_from'] ?? null) ? $r['look_from'] : '',
            'look' => is_string($r['look'] ?? null) ? $r['look'] : null,
            'look_missed' => ($r['look_missed'] ?? false) === true,
            'trial' => ($r['trial'] ?? false) === true,
            'unfinished' => ($r['unfinished'] ?? false) === true,
            'at' => Cast::int($r['at'] ?? null),
        ];
    }

    /** Whether the job of run $run may go on: it is its customer's current run and has not ended. */
    public function goesOn(string $run): bool
    {
        $record = $this->find($run);

        return $record !== null && ! self::ended($record) && $this->store()->get(self::customerKey($record['customer'])) === $run;
    }

    /**
     * Whether another run of customer $customer, its current one and under way, makes the website with code
     * $site that run $run was making: what becomes of that website is then the other run's to say.
     */
    public function takenOver(string $run, string $customer, string $site): bool
    {
        $current = $this->current($customer);

        return $current !== null && $current['run'] !== $run && $current['site'] === $site && self::underWay($current);
    }

    public function move(string $run, string $state): void
    {
        $this->change($run, ['state' => $state]);
    }

    /** @param  string|null  $order  its reference; none for a trial */
    public function done(string $run, ?string $order): void
    {
        $this->change($run, ['state' => PaidWebsiteRun::DONE, 'order' => $order]);
    }

    /** @param  bool|null  $unfinished  a trial's website is there, and was paused before its setup was done; null: as it was known */
    public function fail(string $run, string $reason, ?bool $unfinished = null): void
    {
        $this->change($run, ['state' => PaidWebsiteRun::FAILED, 'reason' => $reason, ...($unfinished === null ? [] : ['unfinished' => $unfinished])]);
    }

    /** The setup of its website is done. */
    public function whole(string $run): void
    {
        $this->change($run, ['unfinished' => false]);
    }

    /** Whether the website does not have the look that was asked for, as the last try knows it. */
    public function look(string $run, bool $missed): void
    {
        $this->change($run, ['look_missed' => $missed]);
    }

    /** @param  Run  $record */
    public static function ended(array $record): bool
    {
        return in_array($record['state'], [PaidWebsiteRun::DONE, PaidWebsiteRun::FAILED], true);
    }

    /** @param  Run  $record */
    public static function underWay(array $record): bool
    {
        return ! self::ended($record) && $record['at'] > now()->subMinutes(self::STALE_MINUTES)->getTimestamp();
    }

    /**
     * The run as it is told: one lost on the way is a failure that pressing again gets past. The website whose look
     * was missed is named to the customer's account owner alone.
     *
     * @param  Run  $record
     */
    public static function told(array $record, bool $toOwner = true): PaidWebsiteRun
    {
        return self::ended($record) || self::underWay($record)
            ? new PaidWebsiteRun($record['run'], $record['state'], $record['order'], $record['reason'], $toOwner && $record['look_missed'] ? $record['look'] : null)
            : new PaidWebsiteRun($record['run'], PaidWebsiteRun::FAILED, null, PaidWebsiteRefused::ERROR);
    }

    /** @param  array{state?: string, order?: string|null, reason?: string, unfinished?: bool, look_missed?: bool}  $changes */
    private function change(string $run, array $changes): void
    {
        $record = $this->find($run);
        if ($record !== null) {
            $this->write([...$record, ...$changes]);
        }
    }

    /** @param  Run  $record */
    private function write(array $record): void
    {
        $this->store()->put(self::runKey($record['run']), [...$record, 'at' => now()->getTimestamp()], now()->addHours(self::HOURS));
    }

    /** Read per call, never kept (Octane). */
    private function store(): Repository
    {
        return Cache::store();
    }

    private static function runKey(string $run): string
    {
        return 'paid-website:run:'.$run;
    }

    private static function customerKey(string $customer): string
    {
        return 'paid-website:customer:'.$customer;
    }

    private static function siteKey(string $site): string
    {
        return 'paid-website:site:'.$site;
    }
}
