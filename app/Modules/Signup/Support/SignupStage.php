<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Where the first website of a customer made at sign-up stands, for step 4: the record of its run
 * (SignupProgress), held against the database where the two may differ.
 *
 * - queued, running or failed: as the record says.
 * - ready: only while the website it names is open, has that address and is the customer's. One that is
 *   closed reads as failed/paused; one that is not the customer's (any more) as failed/account_gone, with
 *   neither its address nor its code.
 * - no record (kept SignupProgress::HOURS): what the database says. No website: NONE, or failed/trial_used
 *   when the email had its trial elsewhere. A website left half made: failed/error, with its own name and
 *   address as the input (halfMade()). An open one: ready, with its address.
 *
 * Holds nothing between calls (Octane).
 */
final readonly class SignupStage
{
    /** The customer has no website and no run to tell of (board 4g). */
    public const string NONE = 'unknown';

    /** What websites() says. */
    public const string NO_WEBSITE = 'none';

    public const string MADE = 'made';

    public const string ELSEWHERE = 'elsewhere';

    public const string TRASHED = 'trashed';

    public function __construct(private SignupProgress $progress, private TrialClaims $claims) {}

    /**
     * @return array{state: string, reason: string|null, site: string|null, hostname: string|null, recorded: bool,
     *     input: array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null}
     */
    public function read(string $customer, int $customerId, int $userId, string $email): array
    {
        $record = $this->progress->get($customer);
        if ($record === null) {
            return $this->ofWebsites($customerId, $userId, $email);
        }

        $stage = ['state' => $record['state'], 'reason' => $record['reason'], 'site' => $record['site'], 'hostname' => $record['hostname'], 'recorded' => true, 'input' => $this->progress->input($customer)];
        if ($record['state'] !== SignupProgress::READY) {
            return $stage;
        }

        $status = $record['site'] === null || $record['hostname'] === null ? null : DB::table('sites')
            ->join('domains', 'domains.site_id', '=', 'sites.id')
            ->where('sites.ulid', $record['site'])
            ->where('sites.tenant_id', $customerId)
            ->whereNull('sites.deleted_at')
            ->where('domains.hostname', $record['hostname'])
            ->value('sites.status');

        return match ($status) {
            'active' => $stage,
            null => self::failed('account_gone') + $stage,
            default => self::failed('paused') + $stage,
        };
    }

    /**
     * The one rule for making the first website of customer $customerId (again), for the page and for
     * RetrySignupWebsite:
     *
     *  - NO_WEBSITE: a run makes it with the name and address the person gives;
     *  - MADE: a run only finishes the website there is, under its own name and address, so none are asked for;
     *  - ELSEWHERE: the same, and $hostname (the address the last run was for; '' when that is not known) is
     *    not its address: only what the website itself says holds, never what that run was asked for;
     *  - TRASHED: a website of theirs, whatever its state was, is in the trash: no run makes another.
     */
    public static function websites(int $customerId, ?string $hostname = null): string
    {
        $sites = DB::table('sites')->where('tenant_id', $customerId)
            ->selectRaw('count(*) as made, count(deleted_at) as trashed, count(*) filter (where exists (select 1 from domains where domains.site_id = sites.id and domains.hostname = ?)) as held', [$hostname ?? ''])
            ->first();

        return match (true) {
            Cast::int($sites->trashed ?? null, 0) > 0 => self::TRASHED,
            Cast::int($sites->made ?? null, 0) > 0 => $hostname === null || Cast::int($sites->held ?? null, 0) > 0 ? self::MADE : self::ELSEWHERE,
            default => self::NO_WEBSITE,
        };
    }

    /**
     * Whether the name and address may still be changed before the website is made: there is none yet, not
     * even half made (that one keeps its own), and no run that may still be waiting in the queue.
     *
     * @param  array{state: string, reason: string|null}  $stage  what read() gave
     * @param  string  $websites  what websites() gave
     */
    public static function editable(array $stage, string $websites): bool
    {
        return $stage['state'] === self::NONE
            || ($websites === self::NO_WEBSITE && $stage['state'] === SignupProgress::FAILED && in_array($stage['reason'], SignupProgress::RETRYABLE, true));
    }

    /**
     * What a new run needs to finish the one website of customer $customerId that was made but never
     * opened, read from the website itself; null when there is no such website, or more than one.
     *
     * @return array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null
     */
    public static function halfMade(int $customerId, int $userId): ?array
    {
        $sites = DB::table('sites')->where('tenant_id', $customerId)->orderBy('id')->limit(2)->get(['id', 'name', 'status', 'deleted_at']);
        $site = $sites->first();
        if ($site === null || $sites->count() !== 1 || $site->status !== 'provisioning' || $site->deleted_at !== null) {
            return null;
        }
        $hostname = self::address(Cast::int($site->id));

        return $hostname === null ? null : [
            'name' => Cast::string($site->name),
            'slug' => strstr($hostname, '.', true) ?: $hostname,
            'hostname' => $hostname,
            'type' => '',
            'template' => null,
            'locale' => app()->getLocale(),
            'user' => $userId,
        ];
    }

    /**
     * What step 4 shows from the customer's websites alone: with no record of a run, or when the record tells
     * of an address that is not the one of the website there is.
     *
     * @return array{state: string, reason: string|null, site: string|null, hostname: string|null, recorded: bool,
     *     input: array{name: string, slug: string, hostname: string, type: string, template: string|null, locale: string, user: int}|null}
     */
    public function ofWebsites(int $customerId, int $userId, string $email): array
    {
        $none = ['state' => self::NONE, 'reason' => null, 'site' => null, 'hostname' => null, 'recorded' => false, 'input' => null];
        $sites = DB::table('sites')->where('tenant_id', $customerId)->orderByRaw("deleted_at is not null, status = 'active' desc, id")->limit(1)->get(['id', 'status', 'deleted_at']);
        $site = $sites->first();
        if ($site === null) {
            return $this->trialUsed($customerId, $email) ? self::failed('trial_used') + $none : $none;
        }
        if ($site->deleted_at !== null) {
            return self::failed('account_gone') + $none;
        }
        $address = $site->status === 'active' ? self::address(Cast::int($site->id)) : null;
        if ($address !== null) {
            return ['state' => SignupProgress::READY, 'hostname' => $address] + $none;
        }
        $input = self::halfMade($customerId, $userId);

        return $input === null ? self::failed('paused') + $none : ['hostname' => $input['hostname'], 'input' => $input] + self::failed('error') + $none;
    }

    /** Whether the email's one free trial went to another customer's website. Unknown counts as no: the run judges it again. */
    private function trialUsed(int $customerId, string $email): bool
    {
        try {
            return $this->claims->configured()
                && $this->claims->isClaimed(TrialClaimKind::Email, $email)
                && ! $this->claims->heldBy(TrialClaimKind::Email, $email, $customerId);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The first address of website $siteId. */
    private static function address(int $siteId): ?string
    {
        $hostname = DB::table('domains')->where('site_id', $siteId)->whereNotNull('verified_at')->orderByDesc('is_primary')->orderBy('id')->value('hostname');

        return is_string($hostname) ? $hostname : null;
    }

    /** @return array{state: string, reason: string, site: null, hostname: null} */
    private static function failed(string $reason): array
    {
        return ['state' => SignupProgress::FAILED, 'reason' => $reason, 'site' => null, 'hostname' => null];
    }
}
