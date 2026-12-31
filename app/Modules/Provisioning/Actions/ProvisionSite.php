<?php

namespace App\Modules\Provisioning\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Forms\Actions\EnsureContactForm;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\HostnameReservedLabelException;
use App\Modules\Provisioning\Exceptions\OwnerChangeRefusedException;
use App\Modules\Provisioning\Exceptions\OwnerIsPlatformStaffException;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Exceptions\TenantSelectionException;
use App\Modules\Provisioning\Support\FreePlan;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\SiteLocale as CurrentLocales;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Models\SiteType;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Genesis: provision a site end-to-end and leave it active (unless the caller opens it itself:
 * `deferActivation`, see ProvisionSiteData). Idempotent (anchored on
 * the unique primary domain), so it is safe for An Vinh and for site #2..#10000.
 * A re-run must name the site's own customer (HostnameOwnedByAnotherTenantException) and one of
 * its own owners (OwnerChangeRefusedException): provisioning never changes who owns a website.
 * The owner is never one of the platform's staff (OwnerIsPlatformStaffException), unless they own that
 * website already and the run is a re-run.
 *
 * Order respects the defense layers: global identity/site rows first, then per-site
 * (RLS) config + RBAC inside the tenant context, then flip the site to 'active'.
 *
 * The single path that creates a website, so the customer-wide `sites.max` holds whoever calls it:
 * a NEW website past the customer's plan limit is refused (SiteLimitReachedException), unless a
 * staff member who was shown the limit goes ahead (`allowOverLimit` with `actorUserId`, which only the
 * console's «Tạo website» sets): the website is then made and the trail records who, the limit and the
 * count, in the same transaction. What counts is Tenancy\Entitlement\SiteLimit's: every website not
 * soft-deleted, whatever its status (suspended, archived, paused, and one left at `provisioning` by a
 * run that failed midway), except one paid up or waiting for its first payment (one past due
 * counts). A website its customer buys (`awaitsPayment`) may be the one past the limit, on the free plan,
 * and never while another waits for its first payment. Re-running for a website that already exists (same
 * hostname) creates nothing and is never refused, which is also how a failed run is finished.
 *
 * Which customer: an existing website always stays with its own (HostnameOwnedByAnotherTenantException
 * when the caller named another, TenantSelectionException when it asked for a new one); a new website goes to the customer the caller chose by id, or to a new
 * customer only when one is asked for explicitly (`newTenantName`), created atomically with it and
 * refused when a customer already carries that name in any letter case (checked under a lock on the
 * name, so two runs at once cannot both create it) unless `allowSameName` says it is a different one.
 *
 * A NEW website starts on a platform subdomain ({slug}.{base}), verified from birth because the
 * platform owns the name. Any other name is refused (HostnameNotPlatformSubdomainException): a
 * customer's domain is attached afterwards and proven by DNS or TXT (design.md §28). Nor may it
 * start on a name a website is still proving (HostnamePendingVerificationException).
 */
final readonly class ProvisionSite
{
    /** Localized slug of the default post category seeded for every site. */
    private const string NEWS_SLUG = 'tin-tuc';

    public function __construct(
        private Tenancy $tenancy,
        private PermissionRegistrar $registrar,
        private RouteSync $routes,
        private TaxonomyPaths $paths,
        private SiteResolver $sites,
        private SiteLimit $siteLimit,
        private FindTenant $find,
        private PlatformStaffRoster $roster,
    ) {}

    /**
     * @param  (Closure(string): void)|null  $ownerMade  told the owner account's ulid when this run creates
     *                                                   that account, once it is committed (never for an account
     *                                                   found already there, whoever made it)
     */
    public function handle(ProvisionSiteData $data, ?Closure $ownerMade = null): Site
    {
        if ($data->awaitsPayment && ! $data->deferActivation) {
            throw new \InvalidArgumentException('A website waiting for its payment is opened by its caller, once judged: deferActivation.');
        }
        if ($data->newSiteUlid !== null && ! Str::isUlid($data->newSiteUlid)) {
            throw new \InvalidArgumentException('newSiteUlid is not a ulid.');
        }

        // The stored form, so `AV1.example.net.` re-runs the site of `av1.example.net`.
        try {
            $hostname = DomainName::parse($data->hostname);
        } catch (DomainChangeRejectedException) {
            throw new HostnameNotPlatformSubdomainException($data->hostname);
        }

        // 1) Global rows (no RLS): tenant, site, primary domain, owner, membership.
        // Only a live domain identifies a site: a name merely waiting on a site is not one.
        $domain = Domain::query()->where('hostname', $hostname)->whereNotNull('verified_at')->first();

        if ($domain === null) {
            // A new site is verified from birth, so only a name the platform owns may start one;
            // any other name is proven through the verification flow (design.md §28).
            if (! DomainName::isPlatformSubdomain($hostname)) {
                $label = DomainName::reservedLabel($hostname);

                throw $label !== null
                    ? new HostnameReservedLabelException($hostname, $label)
                    : new HostnameNotPlatformSubdomainException($hostname);
            }
            // Nor one a website is still proving (attached before its base became a platform base):
            // verifying it here would take it from them. A live row is a re-run, settled under the lock.
            if (Domain::query()->where('hostname', $hostname)->whereNull('verified_at')->exists()) {
                throw new HostnamePendingVerificationException($hostname);
            }

            // Before the website is committed below: a refusal leaves neither it nor a new customer behind.
            // Asked again under the person's lock, where the role is given.
            $this->assertNotStaff(User::query()->firstWhere('email', $data->ownerEmail));

            [$site, $tenant] = DB::transaction(function () use ($data, $hostname): array {
                // the plan before the customer, as for a new customer's plan (tenantForNewSite)
                $freePlan = $data->awaitsPayment ? FreePlan::lockedId() : null;

                // A new customer is created here, in the same transaction as its first website, so
                // a refusal below or a run that fails before the website exists leaves no customer behind.
                $tenant = $this->tenantForNewSite($data);

                // Serialize a customer's new websites: two concurrent provisions must not both pass
                // the limit. Lock first, then count (a soft-deleted website frees its slot).
                // The plan is read under that lock too: a plan change waits for this transaction, or
                // this one for it, so the new website never starts on a plan its customer just left.
                $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail(['id', 'plan_id']);

                // A run for the same hostname may have finished while this one waited on the lock:
                // that makes this a re-run, never refused by the limit — but only of this
                // customer's own website, as for a hostname found before the lock.
                $raced = Domain::query()->where('hostname', $hostname)->whereNotNull('verified_at')->first();
                if ($raced !== null) {
                    $site = $raced->site ?? throw new \RuntimeException("Domain {$hostname} has no site.");
                    if ($site->tenant_id !== $tenant->id) {
                        throw new HostnameOwnedByAnotherTenantException($hostname);
                    }

                    return [$site, $tenant];
                }

                $count = $this->siteLimit->counted($tenant->id);
                $limit = $this->siteLimit->max($tenant->id);

                // staff past the limit: only with a person to name in the trail
                $overLimit = ! $data->awaitsPayment && $count >= $limit;
                if ($data->awaitsPayment) {
                    // under the customer's lock: an order that makes another website wait names the customer,
                    // so it committed before this read or comes after this website exists
                    if ($this->siteLimit->hasAwaiting($tenant->id)) {
                        throw new SiteAwaitsPaymentException;
                    }
                    if (! $this->siteLimit->roomForAwaiting($tenant->id)) {
                        throw new SiteLimitReachedException($count, $limit);
                    }
                } elseif ($overLimit && ! ($data->allowOverLimit && $data->actorUserId !== null)) {
                    throw new SiteLimitReachedException($count, $limit);
                }

                // forceCreate: plan_id is never mass assigned (Site refuses it); this is one of its writers
                $site = Site::query()->forceCreate([
                    'tenant_id' => $tenant->id,
                    // the customer's plan, which every website of theirs carries (ChangeCustomerPlan keeps it);
                    // one still to be paid for starts on the free plan, never on what the customer pays elsewhere
                    'plan_id' => $freePlan ?? $locked->plan_id,
                    'name' => $data->siteName,
                    'status' => 'provisioning',
                    ...($data->newSiteUlid === null ? [] : ['ulid' => $data->newSiteUlid]),
                ]);
                try {
                    Domain::query()->create([
                        'site_id' => $site->id,
                        'hostname' => $hostname,
                        'kind' => 'subdomain',
                        'is_primary' => true,
                        // A platform subdomain is ours by construction: verified from birth.
                        'verified_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Another customer's run committed this name after the re-check (each run locks only
                    // its own customer, so they do not serialize): refuse in plain words, not a stack trace.
                    throw new HostnameOwnedByAnotherTenantException($hostname);
                }

                $this->recordHistory($tenant, $site, $data->actorUserId, $data->awaitsPayment, $data->askedAsTrial);

                if ($overLimit) {
                    // never made past the limit unrecorded: the row is written in this transaction or nothing is
                    Audit::recordOrFail('provisioning.site.limit_overridden', [
                        'site_id' => $site->id,
                        'auditable_type' => $site::class,
                        'auditable_id' => $site->id,
                        'actor_id' => $data->actorUserId,
                        'meta' => ['customer' => $tenant->ulid, 'site' => $site->ulid, 'limit' => $limit, 'count' => $count],
                    ]);
                }

                return [$site, $tenant];
            });
            // The host may be remembered as unknown from a request made before it existed.
            $this->sites->forget($hostname);
        } else {
            $site = $domain->site ?? throw new \RuntimeException("Domain {$hostname} has no site.");
            $tenant = $this->tenantOfExistingSite($site, $data, $hostname);
        }

        // Before any account or role is touched: a re-run never hands the website to someone new.
        // Asked again under the owner lock below, where the owner is actually given.
        $this->tenancy->enter($site->id, function () use ($site, $hostname, $data): void {
            if (! $this->ownsAlready($site->id, $hostname, $data->ownerEmail)) {
                $this->assertNotStaff(User::query()->firstWhere('email', $data->ownerEmail));
            }
        });

        // Functional shape (design.md §15.2): GĐ1 ships only `corporate`. Stamp it idempotently so a
        // re-run also backfills a site provisioned before the type axis existed.
        $siteType = SiteType::query()->where('key', 'corporate')->firstOrFail();
        if ($site->site_type_id !== $siteType->id) {
            $site->forceFill(['site_type_id' => $siteType->id])->save();
        }
        $siteTypeKey = $siteType->key;

        // Make sure the permission catalog exists (idempotent; team-agnostic).
        foreach (PermissionRegistry::permissions() as $permission) {
            Permission::findOrCreate($permission, PermissionRegistry::GUARD);
        }

        // 2) Per-site setup INSIDE the tenant context (RLS + spatie team = this site).
        $this->tenancy->enter($site->id, function () use ($data, $site, $hostname, $tenant, $siteTypeKey, $ownerMade): void {
            // Two runs for one website at once (different owner emails, neither owner yet) both pass
            // the check above: they queue here, and the second finds the first one's owner and is
            // refused before its account or role exists.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['site-owner:'.$site->id]);
            $ownsAlready = $this->ownsAlready($site->id, $hostname, $data->ownerEmail);

            $owner = User::query()->firstWhere('email', $data->ownerEmail);
            if ($owner === null) {
                $owner = new User(['name' => $data->ownerName, 'email' => $data->ownerEmail, 'email_verified_at' => now()]);
                if ($data->ownerPassword !== null) {
                    $owner->password = Hash::make($data->ownerPassword);
                } else {
                    // No password yet, and kept as none, as CreateSignupCustomer does: one nobody knows would
                    // have the admin ask for it. Past the model's cast, which would hash the empty string.
                    $owner->setRawAttributes(['password' => ''] + $owner->getAttributes());
                }
                $owner->save();
                if ($ownerMade !== null) {
                    // only once the account is kept: a rollback below leaves nothing to report
                    $made = $owner->ulid;
                    DB::afterCommit(fn () => $ownerMade($made));
                }
            }
            // On the platform's staff or on websites, never both: someone joining the staff right now is
            // waited for, then seen.
            $this->roster->lockPerson($owner);
            if (! $ownsAlready) {
                $this->assertNotStaff($owner);
            }
            // Attach membership from the User side (Tenancy must not depend on Identity).
            $owner->tenants()->syncWithoutDetaching([$tenant->id]);

            foreach ($data->locales as $locale) {
                SiteLocale::query()->firstOrCreate(
                    ['locale' => $locale],
                    ['is_default' => $locale === $data->defaultLocale, 'enabled' => true],
                );
            }
            app(CurrentLocales::class)->forget(); // a run that adds a language to a website: the rest of it sees the new list

            SiteProfile::query()->firstOrCreate([], $data->profile);

            SiteSetting::query()->firstOrCreate(
                ['group_name' => 'general', 'key' => 'site_name'],
                ['value' => ['default' => $data->siteName]],
            );

            // Entitlement (design.md §15.2): always write the site_type's canonical module
            // set from ModuleCatalog, never from the DTO default — keeps ONE vocabulary.
            foreach (ModuleCatalog::modulesFor($siteTypeKey) as $module) {
                SiteModule::query()->firstOrCreate(['module_key' => $module], ['enabled' => true]);
            }

            // Baseline admin nav section: "Trang" (pages). The dynamic menu (AdminNav)
            // surfaces it ∩ the user's entries.* permissions. More sections (post
            // collections) are added per content type as they ship.
            ContentSection::query()->firstOrCreate(
                ['key' => 'pages'],
                ['label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0],
            );

            // Default "Tin tức" post collection: a post_cat taxonomy + its nav section.
            $news = $this->seedNews($data->defaultLocale);

            // Default storefront navigation: a "primary" menu (home + news), bound to the
            // primary region for the default locale (model-B; EN/JA menus arrive with content).
            $this->seedMenu($data->defaultLocale, $news);

            foreach (PermissionRegistry::tenantRoleTemplates($siteTypeKey) as $name => $spec) {
                $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
                $role->forceFill(['level' => $spec['level'], 'is_system' => true])->save();

                $permissions = $spec['permissions'] === '*'
                    ? PermissionRegistry::TENANT_PERMISSIONS
                    : $spec['permissions'];
                $role->syncPermissions($permissions);
            }

            $owner->assignRole('owner');

            $this->seedHomepage($data, $owner);
            $this->seedContactForm($data);
            $this->seedContactPage($data, $owner);
        });

        $this->registrar->forgetCachedPermissions();

        // 3) Activate, unless the caller opens the website itself once it has judged it: then a new
        // website stays at `provisioning` and an existing one keeps its status.
        if (! $data->deferActivation) {
            $site->update(['status' => 'active']);
            if ($site->wasChanged('status')) {
                event(new PublicSiteChanged($site->id));
            }
        }

        Audit::record('provisioning.site.provisioned', [
            'site_id' => $site->id,
            'actor_id' => $data->actorUserId,
            'auditable_type' => $site::class,
            'auditable_id' => $site->id,
            'meta' => ['hostname' => $hostname, 'owner' => $data->ownerEmail],
        ]);

        return $site->refresh();
    }

    /**
     * Provisioning gives a website its FIRST owner and never another: on a website that already has
     * an owner, the email must be one of them (a re-run that finishes or refreshes it). A website
     * with no owner yet takes one only while it is still being provisioned (a first run that failed
     * midway); a live website whose owners are gone is recovered with `site:recover-owner`, which is
     * audited and mailed — never here. Runs inside the website's tenant context; the website's status
     * is read afresh, as it is now.
     *
     * @return bool whether the email is one of the website's owners already; false: it has none yet
     *
     * @throws OwnerChangeRefusedException
     */
    private function ownsAlready(int $siteId, string $hostname, string $email): bool
    {
        $owners = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereNull('roles.deleted_at')
            ->where('model_has_roles.site_id', $siteId)
            ->where('model_has_roles.model_type', User::class)
            ->where('roles.site_id', $siteId)
            ->where('roles.name', 'owner')
            ->limit(100)
            ->pluck('model_has_roles.model_id');
        $hasOwner = $owners->isNotEmpty();
        $isOwner = $hasOwner && User::query()->whereIn('id', $owners)->where('email', $email)->exists();

        if ($isOwner || (! $hasOwner && Site::query()->whereKey($siteId)->value('status') === 'provisioning')) {
            return $isOwner;
        }

        throw new OwnerChangeRefusedException($hostname);
    }

    /** @throws OwnerIsPlatformStaffException */
    private function assertNotStaff(?User $owner): void
    {
        if ($owner !== null && $this->roster->roleOf($owner) !== null) {
            throw new OwnerIsPlatformStaffException;
        }
    }

    /**
     * The customer's history (tenant_history), in the same transaction as the rows it tells of: a new
     * customer's creation (with the plan it starts on), then the new website — by its ulid and its
     * name as given, never its bigint id. Both name the staff member who asked ($actorUserId, as
     * ChangeCustomerPlan does); with none (the console, a seeder) the row shows "Hệ thống". A website made
     * to be paid for says so, and whether it was asked for as the free trial: that is how its customer's next
     * press knows it again (PaidWebsites).
     */
    private function recordHistory(Tenant $tenant, Site $site, ?int $actorUserId, bool $awaitsPayment, bool $askedAsTrial): void
    {
        if ($tenant->wasRecentlyCreated) {
            TenantHistory::query()->create([
                'tenant_id' => $tenant->id,
                'kind' => TenantHistory::KIND_CUSTOMER_CREATED,
                'to_plan_id' => $tenant->plan_id,
                'actor_user_id' => $actorUserId,
            ]);
        }

        TenantHistory::query()->create([
            'tenant_id' => $tenant->id,
            'kind' => TenantHistory::KIND_SITE_CREATED,
            'meta' => ['site' => $site->ulid, 'site_name' => $site->name, ...($awaitsPayment ? [TenantHistory::AWAITS_PAYMENT => true] : []),
                ...($askedAsTrial ? [TenantHistory::ASKED_AS_TRIAL => true] : [])],
            'actor_user_id' => $actorUserId,
        ]);
    }

    /** The customer a NEW website goes to: one created on request, one chosen by id, or (DTO callers) by name. */
    private function tenantForNewSite(ProvisionSiteData $data): Tenant
    {
        if ($data->newTenantName !== null) {
            if (! $data->allowSameName) {
                // site:provision checks this before asking anything; two runs at once both pass that check,
                // so the second waits here for the first to commit and then sees its customer.
                $folded = mb_strtolower(trim($data->newTenantName));
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['tenant_name:'.$folded]);
                $namesakes = $this->find->namesakes($data->newTenantName);
                if ($namesakes !== '') {
                    throw TenantSelectionException::nameExists($data->newTenantName, $namesakes);
                }
            }

            $tenant = new Tenant(['name' => $data->newTenantName]);
            if ($data->newTenantUlid !== null) {
                // the caller's code for it (a fresh ulid), so it can find out afterwards whether this run made it
                if (! Str::isUlid($data->newTenantUlid)) {
                    throw new \InvalidArgumentException('newTenantUlid is not a ulid.');
                }
                $tenant->ulid = $data->newTenantUlid;
            }
            if ($data->newTenantPhone !== null && trim($data->newTenantPhone) !== '') {
                $tenant->contact_phone = $data->newTenantPhone;
            }
            if ($data->newTenantPlanId !== null) {
                // only a plan on sale, read under a share lock so it cannot stop being sold meanwhile;
                // forceFill: plan_id is never mass assigned (Tenant refuses it), and this is one of its writers
                if (! Plan::query()->whereKey($data->newTenantPlanId)->where('is_active', true)->sharedLock()->exists()) {
                    throw new PlanChangeRejectedException('plan_not_sold');
                }
                $tenant->forceFill(['plan_id' => $data->newTenantPlanId]);
            }
            $tenant->save();

            return $tenant;
        }

        return $data->tenantId !== null
            ? Tenant::query()->findOrFail($data->tenantId)
            : Tenant::query()->firstOrCreate(['name' => $data->tenantName]);
    }

    /**
     * A website that already exists keeps its own customer: a caller that asked for a NEW customer
     * is told which one owns it (nothing minted); anything else must name the owner (ownTenant).
     */
    private function tenantOfExistingSite(Site $site, ProvisionSiteData $data, string $hostname): Tenant
    {
        $owner = $site->tenant;
        if ($data->newTenantName !== null && $owner !== null) {
            throw TenantSelectionException::hostTaken($hostname, $owner->ulid);
        }

        return $this->ownTenant($site, $data, $hostname);
    }

    /**
     * A re-run continues an existing site, so the input must name that site's own customer: by id
     * when given (it wins over the name), else by exact name. Anything else — another customer, an
     * unknown name, a removed customer — is refused before any write, or the owner would become an
     * owner of another customer's website. Returns the site's tenant, never a lookup by name (names
     * are not unique).
     */
    private function ownTenant(Site $site, ProvisionSiteData $data, string $hostname): Tenant
    {
        $tenant = $site->tenant;

        $named = $tenant !== null && ($data->tenantId !== null
            ? $tenant->id === $data->tenantId
            : $tenant->name === $data->tenantName);

        if (! $named) {
            throw new HostnameOwnedByAnotherTenantException($hostname);
        }

        return $tenant;
    }

    /**
     * Seed a live published homepage so a provisioned site is immediately reachable
     * (the seed of "site sống <10 phút"). Idempotent on the home route.
     */
    private function seedHomepage(ProvisionSiteData $data, User $owner): void
    {
        if (SiteRoute::query()->where('path', '/')->exists()) {
            return;
        }

        $entry = Entry::query()->create([
            'type' => 'page',
            'status' => 'published',
            'author_id' => $owner->id,
            'published_at' => now(),
        ]);

        $entry->translations()->create([
            'locale' => $data->defaultLocale,
            'title' => $data->siteName,
            'slug' => 'home',
            'status' => 'published',
            // A composed homepage: components sourced from different objects.
            'body' => ['blocks' => [
                ['type' => 'hero', 'props' => [
                    'heading' => $data->siteName,
                    'subheading' => 'Chào mừng đến với '.$data->siteName,
                ]],
                ['type' => 'latest_posts', 'props' => ['heading' => 'Tin mới nhất', 'limit' => 3]],
                ['type' => 'cta', 'props' => [
                    'heading' => 'Liên hệ '.$data->siteName,
                    'button_label' => 'Liên hệ ngay',
                    'button_url' => '/lien-he',
                ]],
            ]],
        ]);

        SiteRoute::query()->create([
            'locale' => $data->defaultLocale,
            'path' => '/',
            'entry_id' => $entry->id,
        ]);
    }

    /**
     * Seed a published contact page at /lien-he so the homepage CTA (button_url '/lien-he')
     * resolves on every provisioned site. Generic by default (owner fills NAP via the editor);
     * a site's real NAP is seeded later. Idempotent on the contact route.
     */
    private function seedContactPage(ProvisionSiteData $data, User $owner): void
    {
        $existing = SiteRoute::query()->where('path', '/lien-he')->with('entry:id,ulid')->first();
        if ($existing !== null) {
            if ($existing->entry !== null) {
                app(LinkContactPage::class)->handle($existing->entry->ulid);
            }

            return;
        }

        $entry = Entry::query()->create([
            'type' => 'page',
            'status' => 'published',
            'author_id' => $owner->id,
            'published_at' => now(),
        ]);

        $entry->translations()->create([
            'locale' => $data->defaultLocale,
            'title' => 'Liên hệ',
            'slug' => 'lien-he',
            'status' => 'published',
            'body' => ['blocks' => [
                ['type' => 'contact', 'props' => [
                    'heading' => 'Liên hệ '.$data->siteName,
                ]],
                // The lead-capture form (seeded by seedContactForm) submits to /forms/contact.
                ['type' => 'form', 'props' => ['form_key' => 'contact']],
            ]],
        ]);

        SiteRoute::query()->create([
            'locale' => $data->defaultLocale,
            'path' => '/lien-he',
            'entry_id' => $entry->id,
        ]);

        app(LinkContactPage::class)->handle($entry->ulid);
    }

    /**
     * Seed the lead-capture contact form (key 'contact') + its fields, so the storefront 'form'
     * block on /lien-he has a form to render and submit to. Lead notifications default to the
     * owner's email (a tenant can edit recipients later). Idempotent — anchored on the unique
     * (site_id, key) and each field's (form_id, key); a re-run never duplicates.
     */
    private function seedContactForm(ProvisionSiteData $data): void
    {
        app(EnsureContactForm::class)->handle([$data->ownerEmail]);
    }

    /**
     * Seed the default "Tin tức" (news) post collection: a post_cat taxonomy + the admin
     * nav section bound to it (entry_type=post). Idempotent — the section is anchored on
     * the unique (site_id, key); the taxonomy (which has no natural unique key) on its
     * localized slug. Runs inside the tenant context so site_id is stamped + RLS-scoped.
     */
    private function seedNews(string $locale): Taxonomy
    {
        $category = $this->firstOrCreateNewsCategory($locale);

        ContentSection::query()->firstOrCreate(
            ['key' => 'posts'],
            [
                'label' => 'Tin tức',
                'entry_type' => 'post',
                'taxonomy_id' => $category->id,
                'permission_prefix' => 'entries',
                'sort_order' => 1,
            ],
        );

        // Give the category a storefront list route (/tin-tuc). Best-effort: never break
        // genesis if an existing page already owns that path (category admin resolves later).
        $translation = $category->translationFor($locale);
        if ($translation instanceof TaxonomyTranslation) {
            try {
                $this->routes->syncTaxonomy($category, $locale, $translation->slug);
            } catch (RouteConflictException) {
                // A page already owns this path; leave it.
            }
        }

        return $category;
    }

    /**
     * Seed the default storefront navigation: a "primary" menu with Trang chủ (home — a
     * dynamic link → '/') + Tin tức (the news category), bound to the 'primary' region for
     * the default locale. An Vinh is model-B (a menu per language) — EN/JA menus + their
     * assignments arrive with that content. Idempotent: the menu is anchored on its handle,
     * each item on its target, the assignment on (region, locale). Runs inside the tenant
     * context so site_id is stamped + RLS-scoped; items are same-site by composite FK.
     */
    private function seedMenu(string $locale, Taxonomy $news): void
    {
        $menu = Menu::query()->firstOrCreate(
            ['handle' => 'main-'.$locale],
            ['name' => 'Menu chính', 'locales' => null],
        );

        // A matching item staff moved to the trash stays there: a re-run neither duplicates it nor
        // brings it back.
        $home = MenuItem::withTrashed()->firstOrCreate(
            ['menu_id' => $menu->id, 'link_type' => 'dynamic', 'dynamic_key' => 'home'],
            ['position' => 0],
        );
        $home->translations()->firstOrCreate(['locale' => $locale], ['label' => 'Trang chủ']);

        $newsItem = MenuItem::withTrashed()->firstOrCreate(
            ['menu_id' => $menu->id, 'link_type' => 'taxonomy', 'routable_type' => 'taxonomy', 'routable_id' => $news->id],
            ['position' => 1],
        );
        $newsItem->translations()->firstOrCreate(['locale' => $locale], ['label' => 'Tin tức']);

        MenuAssignment::query()->firstOrCreate(
            ['region_key' => 'primary', 'locale' => $locale],
            ['menu_id' => $menu->id],
        );
    }

    /** The post category, looked up by its localized slug (taxonomies have no unique key). */
    private function firstOrCreateNewsCategory(string $locale): Taxonomy
    {
        $existing = TaxonomyTranslation::query()
            ->where('locale', $locale)
            ->where('slug', self::NEWS_SLUG)
            ->first();

        if ($existing !== null) {
            return Taxonomy::query()->findOrFail($existing->taxonomy_id);
        }

        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $this->paths->refreshBranch($category->id);
        $category->translations()->create([
            'locale' => $locale,
            'name' => 'Tin tức',
            'slug' => self::NEWS_SLUG,
        ]);

        return $category;
    }
}
