<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Jobs\SaveCustomerBuyer;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * A customer's invoice details saved from a page of its website. The page's request runs inside one database
 * transaction and SaveBillingAccount::forCustomer() must run outside any, so the request checks and queues
 * (start()), a job saves (SaveCustomerBuyer), and the page asks how it ended (outcome()).
 *
 *  - The fields are checked in the request, so an error is told at once; the support session is refused there
 *    too, as the job has none to read. The job asks everything else again.
 *  - One save per customer at a time: a press while another is under way is refused, never dropped in silence.
 *  - How a save ended is one word in the cache, kept ANSWER_KEPT seconds under the website, the member and the save:
 *    no other member, and no other website, can ask for it, and it never holds what was typed.
 *  - A job may start only within START_WITHIN seconds of the press and runs TIMEOUT seconds at most, so once
 *    ANSWER_WITHIN seconds went by with no answer nothing is saved any more: the page may say so.
 */
final readonly class BuyerSave
{
    public const string SAVED = 'saved';

    public const string NOT_ALLOWED = 'not_allowed';

    /**
     * Not known to be saved, for a reason the customer cannot mend: the job broke or never ran. It may have broken
     * once the details were stored: the page looks there. Every other outcome is a BillingAccountRefused reason.
     */
    public const string FAILED = 'failed';

    public const int START_WITHIN = 60;

    public const int ANSWER_WITHIN = self::START_WITHIN + SaveCustomerBuyer::TIMEOUT + 10;

    /** Seconds an answer is kept: asked for later than that after the press, no answer says nothing of how the save ended. */
    public const int ANSWER_KEPT = 600;

    public function __construct(private SupportSession $support, private BillingAccess $staff) {}

    /**
     * Whether $actor may change the invoice details from the current website: its customer's account owner,
     * holding `billing.manage`, outside a support session, while the platform switch is on (staff who own an
     * account are not asked it, as in SaveBillingAccount::forCustomer()).
     */
    public function may(User $actor): bool
    {
        return $this->customer($actor) !== null;
    }

    /**
     * Whether $actor, who may not change them (may()), is told that the customer's account owner does: they are
     * another member, or a support session runs. Not while the platform switch is off, when the owner may not
     * either, nor of a customer without an owner.
     */
    public function ownersAlone(User $actor): bool
    {
        $current = app(CurrentSite::class);

        if (! $current->hasId() || ! CheckoutSwitch::enabled()) {
            return false;
        }
        $owner = self::website($current->id())->value('t.owner_user_id');

        return $owner !== null && ($this->support->active() || Cast::int($owner) !== Cast::int($actor->getKey()));
    }

    /**
     * Checks the details and queues their saving, once the caller's transaction commits.
     *
     * @param  array<string, mixed>  $input  as SaveBillingAccount::forCustomer()
     * @return string the save, to ask outcome() for
     *
     * @throws AuthorizationException
     * @throws ValidationException a field refused, with its reason
     * @throws BillingAccountRefused gateway_unavailable: another save of this customer is not answered yet
     */
    public function start(User $actor, array $input): string
    {
        $this->support->forbid();
        $customer = $this->customer($actor) ?? throw new AuthorizationException;
        $input = array_intersect_key($input, array_flip(SaveBillingAccount::FIELDS));
        SaveBillingAccount::buyer($customer['ulid'], $input);

        $save = (string) Str::ulid();
        if (! Cache::add(self::customerKey($customer['ulid']), $save, self::ANSWER_WITHIN)) {
            throw new BillingAccountRefused(BillingAccountRefused::GATEWAY_UNAVAILABLE);
        }

        $job = new SaveCustomerBuyer($save, $customer['ulid'], $customer['site'], Cast::int($actor->getKey()), now()->getTimestamp(), $input);
        DB::afterRollBack(fn () => $this->release($customer['ulid'], $save));
        DB::afterCommit(function () use ($job): void {
            try {
                // none is under way (asked above): the one-job lock of a save that was lost must not swallow this one
                (new UniqueLock(Cache::store()))->release($job);
                dispatch($job);
            } catch (Throwable $e) {
                report($e);
                $this->end($job, self::FAILED);
            }
        });

        return $save;
    }

    /** How the save $save that $actor started on the current website ended; null while it is not known. */
    public function outcome(User $actor, string $save): ?string
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId() || ! Str::isUlid($save)) {
            return null;
        }
        $site = DB::table('sites')->where('id', $current->id())->value('ulid');
        $outcome = is_string($site) ? Cache::get(self::outcomeKey($site, Cast::int($actor->getKey()), $save)) : null;

        return is_string($outcome) ? $outcome : null;
    }

    /** Told by the job: how it ended. */
    public function end(SaveCustomerBuyer $job, string $outcome): void
    {
        Cache::put(self::outcomeKey($job->site, $job->userId, $job->save), $outcome, self::ANSWER_KEPT);
        $this->release($job->customer, $job->save);
    }

    /** @return array{ulid: string, site: string}|null the customer $actor may change the details of, and the current website */
    private function customer(User $actor): ?array
    {
        $current = app(CurrentSite::class);
        if (! $current->hasId() || $this->support->active() || ! Gate::forUser($actor)->allows('pay', CustomerBilling::class)) {
            return null;
        }
        $row = self::website($current->id())->where('t.owner_user_id', $actor->getKey())->first(['t.ulid', 's.ulid as site']);
        if (! $row instanceof stdClass || (! CheckoutSwitch::enabled() && ! $this->staff->allows($actor))) {
            return null;
        }

        return ['ulid' => Cast::string($row->ulid), 'site' => Cast::string($row->site)];
    }

    /** The website $siteId with its customer. */
    private static function website(int $siteId): Builder
    {
        return DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('s.id', $siteId)->whereNull('s.deleted_at')->whereNull('t.deleted_at');
    }

    private function release(string $customer, string $save): void
    {
        if (Cache::get(self::customerKey($customer)) === $save) {
            Cache::forget(self::customerKey($customer));
        }
    }

    private static function customerKey(string $customer): string
    {
        return 'billing-buyer:customer:'.$customer;
    }

    private static function outcomeKey(string $site, int $user, string $save): string
    {
        return "billing-buyer:save:{$site}:{$user}:{$save}";
    }
}
