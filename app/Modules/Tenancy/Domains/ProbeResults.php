<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Where the DNS answers of a check by hand wait between the job that asked (ProbeDomain) and the
 * request of the member who writes them (CheckDomain::apply).
 *
 *  - Addressed by site, name and a random token only the member's own screen holds: another site,
 *    another name or an unknown token finds nothing.
 *  - Taken once, and gone after SECONDS when nobody came for it. What they came to (settle) is kept
 *    for SECONDS more under the same address, as bare status words: a screen whose reply was lost
 *    asks again and hears the same outcome, with nothing left to write.
 *  - Kept as plain values and rebuilt with every field checked, the site and the names against the
 *    ones asked for: anything unexpected is "no result", never a verified name.
 */
final readonly class ProbeResults
{
    /** Seconds an answer waits to be taken: longer than the screen looks for it, short enough to be fresh. */
    public const int SECONDS = 120;

    /**
     * Seconds after the press for which the screen waits for the answers; then it says DNS could not
     * be asked. A job whose turn comes later than that asks nothing (ProbeDomain).
     */
    public const int WAIT_SECONDS = 45;

    private const array POINTING = [null, 'not_pointing', 'points_elsewhere', 'dns_lame', 'dns_unknown'];

    private const array STATUSES = ['verified', 'not_pointing', 'points_elsewhere', 'dns_lame', 'dns_unknown', 'needs_proof'];

    public static function token(): string
    {
        return Str::random(40);
    }

    public function keep(string $token, DomainProbe $probe): void
    {
        Cache::put(self::key($token, $probe->siteId, $probe->host), ['probe' => self::plain($probe)], self::SECONDS);
    }

    /** The name could not be asked about at all (the job broke, or was never queued). */
    public function keepFailure(string $token, int $siteId, string $host): void
    {
        Cache::put(self::key($token, $siteId, $host), ['probe' => false], self::SECONDS);
    }

    /**
     * The answers for this site's $host, once. False when DNS could not be asked; null when there is
     * nothing (not answered yet, already taken, too old, or not this site's, name's or token's).
     */
    public function take(string $token, int $siteId, string $host): DomainProbe|false|null
    {
        $kept = Cache::pull(self::key($token, $siteId, $host));
        $probe = is_array($kept) ? $kept['probe'] ?? null : null;

        return $probe === false ? false : self::rebuild($probe, $siteId, $host);
    }

    /** What the answers came to, for a screen that asks again: the statuses only. */
    public function settle(string $token, int $siteId, string $host, DomainCheck $check): void
    {
        Cache::put(self::key($token, $siteId, $host).':settled', ['status' => $check->status, 'twin' => $check->twin?->status], self::SECONDS);
    }

    /**
     * The outcome settle() kept for this site's $host, or null.
     *
     * @return array{status: value-of<self::STATUSES>, twin: value-of<self::STATUSES>|null}|null
     */
    public function settled(string $token, int $siteId, string $host): ?array
    {
        $kept = Cache::get(self::key($token, $siteId, $host).':settled');
        $status = is_array($kept) ? $kept['status'] ?? null : null;
        $twin = is_array($kept) ? $kept['twin'] ?? null : null;

        if (! in_array($status, self::STATUSES, true) || ($twin !== null && ! in_array($twin, self::STATUSES, true))) {
            return null;
        }

        return ['status' => $status, 'twin' => $twin];
    }

    private static function key(string $token, int $siteId, string $host): string
    {
        return 'domain-probe:'.$siteId.':'.$host.':'.$token;
    }

    /** @return array<string, mixed> */
    private static function plain(DomainProbe $probe): array
    {
        return [
            'site_id' => $probe->siteId,
            'host' => $probe->host,
            'txt_name' => $probe->txtName,
            'txt_value' => $probe->txtValue,
            'pointing' => $probe->pointing,
            'proved' => $probe->proved,
            'seen' => $probe->seen,
            'twin' => $probe->twin !== null ? self::plain($probe->twin) : null,
        ];
    }

    private static function rebuild(mixed $row, int $siteId, string $host, bool $isTwin = false): ?DomainProbe
    {
        if (! is_array($row) || ($row['site_id'] ?? null) !== $siteId || ($row['host'] ?? null) !== $host) {
            return null;
        }

        // A missing `pointing` must not read as null, which means "points here".
        $pointing = array_key_exists('pointing', $row) ? $row['pointing'] : false;
        $txtName = $row['txt_name'] ?? null;
        $txtValue = $row['txt_value'] ?? null;
        $proved = $row['proved'] ?? null;
        $seen = $row['seen'] ?? null;

        if (! in_array($pointing, self::POINTING, true) || ! is_string($txtName) || ! is_string($txtValue) || ! is_bool($proved) || ! is_string($seen)) {
            return null;
        }

        $probe = new DomainProbe($siteId, $host, $txtName, $txtValue, $pointing, $proved, $seen);

        if (($row['twin'] ?? null) === null) {
            return $probe;
        }

        // The other spelling of this name and nothing else, one level deep.
        $twin = $isTwin ? null : self::rebuild($row['twin'], $siteId, DomainName::sibling($host), isTwin: true);

        return $twin !== null ? $probe->withTwin($twin) : null;
    }
}
