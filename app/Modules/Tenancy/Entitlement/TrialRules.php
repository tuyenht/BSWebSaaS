<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The free trial's limits for the current website (billing-pricing-spec §12.9, §12.12), read through
 * Entitlement, so a website's own override wins over its plan and every other plan keeps the
 * registry's default: no cap, found by search engines, no ad. Only the trial plan grants the `trial.*`
 * keys and `seo.indexable` off; `media.storage_mb` and `users.max` are every plan's limits, the trial's
 * being 300 MB and 2 accounts.
 *
 * Where each one bites:
 *  - `trial.entries_max`, `trial.products_max`: a new page or post, a new product (hasRoom(), called by
 *    the module that writes the row, in the transaction that writes it);
 *  - `media.storage_mb`: MediaStorage refuses an upload past it on a trial website even while the
 *    platform switch `media.storage_enforce` is off (isTrial());
 *  - `users.max`: SiteHeadcount, for every plan;
 *  - `seo.indexable`: SiteSeo (noindex on every page, robots.txt closed, no sitemap), its value riding the
 *    storefront's one settings read (indexableExpression(), indexableFrom());
 *  - `trial.ads_after_days`, `trial.footer_notice`: the platform's ad block and the footer's trial line
 *    (Theme's TrialNotices); both, and the creation date the ad day counts from, ride the storefront's one
 *    settings read (createdExpression(), adsFromOf());
 *  - `trial.form_submissions_monthly`: how many leads a month may email the website's owner; past it a lead
 *    is still kept and listed, only its email is not sent (Forms' TrialLeadMails, through hasRoom()).
 *
 * No site context → the registry defaults (no cap, indexable, no ad), as Entitlement answers.
 */
final readonly class TrialRules
{
    public const string ENTRIES = 'trial.entries_max';

    public const string PRODUCTS = 'trial.products_max';

    public const string STORAGE = 'media.storage_mb';

    public const string ACCOUNTS = 'users.max';

    public const string INDEXABLE = 'seo.indexable';

    public const string ADS = 'trial.ads_after_days';

    public const string FORM_LEADS = 'trial.form_submissions_monthly';

    public const string FOOTER_NOTICE = 'trial.footer_notice';

    /**
     * "On the free trial" as one SQL condition on a `sites` row named `s`: the plan it carries, else its
     * customer's, is the free one (plans.is_free); no plan at all is no trial. isTrial() reads one website
     * with it; the idle-trial pause (Billing) and the reopening of a paused website that left the trial
     * filter whole batches with it, so the rule is written once. Names tables and columns only.
     */
    public const string ON_FREE_PLAN = 'exists (select 1 from tenants t join plans p on p.id = coalesce(s.plan_id, t.plan_id) where t.id = s.tenant_id and p.is_free)';

    public function __construct(
        private Entitlement $entitlement,
        private CurrentSite $current,
    ) {}

    /** How many pages and posts the website may hold, its Trash included. */
    public function entriesMax(): int
    {
        return $this->limit(self::ENTRIES);
    }

    /** How many products the website may hold, its Trash included. */
    public function productsMax(): int
    {
        return $this->limit(self::PRODUCTS);
    }

    /** The media library's room, in megabytes. */
    public function storageMb(): int
    {
        return $this->limit(self::STORAGE);
    }

    /** How many people may hold an account on the website, pending invitations included (SiteHeadcount). */
    public function accountsMax(): int
    {
        return $this->limit(self::ACCOUNTS);
    }

    /** How many leads a month may email the website's owner (TrialLeadMails); the registry default is no cap. */
    public function formLeadsMonthly(): int
    {
        return $this->limit(self::FORM_LEADS);
    }

    /**
     * formLeadsMonthly() as SQL, for a screen that reads it inside a statement it runs anyway (no round trip of
     * its own); formLeadsMonthlyFrom() reads what it yielded. Inside a site context only.
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function formLeadsMonthlyExpression(): array
    {
        return $this->entitlement->featureValueExpression(self::FORM_LEADS);
    }

    /**
     * The limit $key (ENTRIES, PRODUCTS) as SQL, for a screen that reads it inside a statement it runs anyway;
     * limitFrom() reads what it yielded. Inside a site context only.
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function limitExpression(string $key): array
    {
        return $this->entitlement->featureValueExpression($key);
    }

    /** The limit $key from what limitExpression() yielded. */
    public function limitFrom(mixed $stored, string $key): int
    {
        return Cast::int($this->entitlement->valueFrom($stored, $key));
    }

    /**
     * isTrial() as SQL, for a screen that reads it inside a statement it runs anyway: true on the free trial, false
     * or NULL otherwise (no plan, a website in the trash). Without a site context, false.
     *
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function onTrialExpression(): array
    {
        if (! $this->current->hasId()) {
            return ['select false', []];
        }

        return ['select '.self::ON_FREE_PLAN.' from sites s where s.id = ? and s.deleted_at is null', [$this->current->id()]];
    }

    /** formLeadsMonthly() from what formLeadsMonthlyExpression() yielded. */
    public function formLeadsMonthlyFrom(mixed $stored): int
    {
        return Cast::int($this->entitlement->valueFrom($stored, self::FORM_LEADS));
    }

    /** Whether the website's plan lets search engines find it (the website's own «Cho Google tìm thấy» setting comes on top, SiteSeo). */
    public function indexable(): bool
    {
        if (! $this->current->hasId()) {
            return $this->indexableFrom(null);
        }
        [$sql, $bindings] = $this->indexableExpression();

        return $this->indexableFrom(DB::scalar("select {$sql}", $bindings));
    }

    /**
     * indexable() as one SQL expression, for a read that already goes to the database (the storefront's
     * settings read): pass what it yields to indexableFrom(). With no website open it is null, the
     * registry's default (found by search engines), as indexable() answers.
     *
     * @return array{0: literal-string, 1: list<int|string>} the SQL and its bindings
     */
    public function indexableExpression(): array
    {
        if (! $this->current->hasId()) {
            return ['null::jsonb', []];
        }
        /** @var array{0: literal-string, 1: list<int|string>} $expression built from constants only; the key and the website go in the bindings */
        $expression = $this->entitlement->featureValueExpression(self::INDEXABLE);

        return $expression;
    }

    /** indexable() from what indexableExpression() yielded (the stored jsonb, or null for the default). */
    public function indexableFrom(mixed $stored): bool
    {
        return (bool) $this->entitlement->valueFrom($stored, self::INDEXABLE);
    }

    /**
     * From when the platform's ad block shows on the website: its creation plus `trial.ads_after_days`
     * days, or null for never — the key's default (FeatureRegistry::LIMIT_MAX, which is never added to a
     * date), a moment past any calendar, no site context, a website in the trash.
     */
    public function adsFrom(): ?CarbonImmutable
    {
        if (! $this->current->hasId()) {
            return null;
        }
        $days = $this->limit(self::ADS);
        if ($days >= FeatureRegistry::LIMIT_MAX) {
            return null;
        }
        $created = Site::query()->whereKey($this->current->id())->value('created_at');

        return $created instanceof DateTimeInterface ? self::daysAfter($created, $days) : null;
    }

    /**
     * The website's creation as one SQL expression (a jsonb string, NULL for a website in the trash), for a
     * read that already goes to the database; adsFromOf() reads it. Inside a site context only.
     *
     * @return array{0: literal-string, 1: list<int>} the SQL and its bindings
     */
    public function createdExpression(): array
    {
        return ['(select to_jsonb(s.created_at) from sites s where s.id = ? and s.deleted_at is null)', [$this->current->id()]];
    }

    /**
     * adsFrom() from values already read: the stored `trial.ads_after_days` (featureValueExpression(), null
     * for the default) and the creation time createdExpression() yielded.
     */
    public function adsFromOf(mixed $storedDays, mixed $created): ?CarbonImmutable
    {
        $days = Cast::int($this->entitlement->valueFrom($storedDays, self::ADS));
        if ($days >= FeatureRegistry::LIMIT_MAX || ! is_string($created) || $created === '') {
            return null;
        }

        return self::daysAfter(CarbonImmutable::parse($created), $days);
    }

    /** $created plus $days days in UTC, or null when no calendar reaches it. */
    private static function daysAfter(DateTimeInterface $created, int $days): ?CarbonImmutable
    {
        $from = CarbonImmutable::instance($created)->utc();
        // a number of days no calendar reaches is never, like the default
        if ($days > (9999 - $from->year) * 366) {
            return null;
        }

        return $from->addDays($days);
    }

    /**
     * Whether the website is on the free trial: the plan it carries (else its customer's) is the free one
     * (plans.is_free). One query. No site context, no plan, a website in the trash → false.
     */
    public function isTrial(): bool
    {
        if (! $this->current->hasId()) {
            return false;
        }

        return (bool) DB::scalar(
            'select '.self::ON_FREE_PLAN.' from sites s where s.id = ? and s.deleted_at is null',
            [$this->current->id()],
        );
    }

    /**
     * Whether one more row fits under the cap $key (ENTRIES, PRODUCTS, FORM_LEADS) on the current website. Call it in
     * the transaction that writes the row, before the write. A website without a cap (every plan but the
     * trial) costs one query and waits for nobody here; a plan with a number of pages takes the lock of
     * ENTRIES for each new page (Cms's PageCap). A capped one takes the cap's lock for the website, held to
     * the end of the transaction, so two saves cannot both take the last place, then counts the rows it
     * holds: $count is given the cap and need not count past it. Take the lock before any other lock the
     * write takes (the page tree's, PageRules::lock).
     *
     * @param  Closure(int): int  $count
     */
    public function hasRoom(string $key, Closure $count): bool
    {
        $limit = $this->limit($key);
        if ($limit >= FeatureRegistry::LIMIT_MAX) {
            return true;
        }
        $this->lock($key);

        return $count($limit) < $limit;
    }

    /**
     * The lock of the cap $key for the current website, held to the end of the transaction (taking it again
     * is free). With $wait false it is taken only when nobody else holds it; whether it is held now.
     */
    public function lock(string $key, bool $wait = true): bool
    {
        $name = ['trial-cap:'.$key.':'.$this->current->id()];
        if (! $wait) {
            return (bool) DB::scalar('select pg_try_advisory_xact_lock(hashtextextended(?, 0))', $name);
        }
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', $name);

        return true;
    }

    /** A limit's value for the current website, in one query (a site context), else the registry default. */
    private function limit(string $key): int
    {
        if (! $this->current->hasId()) {
            return Cast::int(FeatureRegistry::default($key));
        }
        [$sql, $bindings] = $this->entitlement->featureValueExpression($key);

        return Cast::int($this->entitlement->valueFrom(DB::scalar("select {$sql}", $bindings), $key));
    }
}
