<?php

use App\Modules\Admin\Support\SiteDomains;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\ProbeDomain;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Fixtures\FakeDns;

/*
 * Who may change a site's own domains (design.md §28): a member holding domains.manage on the
 * site's admin, platform staff holding platform.sites.manage on the console — and nobody on a
 * member's behalf during a support session. Every change names the person who made it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    RateLimiter::clear('domain-https:shop.example');
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $this->dns = FakeDns::install();
    Queue::fake();
});

/** A fresh user holding the corporate role template $name in $site. */
function sdMember(int $site, string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];
    $user = User::factory()->create();

    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $perms, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user;
}

function sdStaff(string $role): User
{
    $user = User::factory()->create(['name' => 'Staff '.$role]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

/** Run $action as $member on the admin of $site — as themselves, or with staff signed in as them. */
function sdOnSite(User $member, Closure $action, int $site = 1, bool $support = false): mixed
{
    $session = app('session')->driver();
    $session->flush();
    request()->setLaravelSession($session);
    auth()->login($member);
    if ($support) {
        app(SupportSession::class)->start(sdStaff('support'), $member, $site, 'Kiểm tra', now()->addMinutes(30));
    }

    try {
        return app(Tenancy::class)->enter($site, $action);
    } finally {
        $session->flush();
        auth()->logout();
        app(TeamContext::class)->forget();
    }
}

/** Run the DNS job the last check queued, as the queue's worker does: in no site, with nobody signed in. */
function sdAnswer(): void
{
    $job = Queue::pushed(ProbeDomain::class)->last();
    assert($job instanceof ProbeDomain);
    app()->call([$job, 'handle']);
}

/** A whole check on the admin of $site: started in one request, asked on the queue, written in a later one. */
function sdCheck(User $member, string $domain, int $site = 1): ?DomainCheck
{
    $token = sdOnSite($member, fn () => app(SiteDomains::class)->startCheck($member, $domain), $site);
    sdAnswer();

    return sdOnSite($member, fn () => app(SiteDomains::class)->finishCheck($member, $domain, $token), $site);
}

/** @return list<array{action: string, actor_label: ?string, site_id: int}> */
function sdTrail(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')
        ->where('action', 'like', 'tenancy.domain.%')->orderBy('id')
        ->get(['action', 'actor_label', 'site_id'])
        ->map(fn (object $row): array => ['action' => $row->action, 'actor_label' => $row->actor_label, 'site_id' => $row->site_id])
        ->all();
}

function sdCustomDomains(): int
{
    return DB::connection('pgsql_admin')->table('domains')->where('kind', 'custom')->count();
}

it('lets a member who manages domains take a domain from attached to primary, naming them at every step', function (string $role): void {
    $member = sdMember(1, $role);
    $this->dns->pointHere('shop.example');

    sdOnSite($member, function () use ($member): void {
        $domains = app(SiteDomains::class);

        $created = $domains->attach($member, 'https://Shop.Example/');
        expect(array_map(fn ($row) => $row->hostname, $created))->toBe(['shop.example', 'www.shop.example']);
    });

    // Verified, and its HTTPS requested with it in the member's name: no step of their own.
    $check = sdCheck($member, 'shop.example');
    expect($check?->verified())->toBeTrue()->and($check?->httpsRequested)->toBe(['shop.example']);

    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->update(['ssl_status' => 'active']);

    sdOnSite($member, function () use ($member): void {
        expect(app(SiteDomains::class)->makePrimary($member, 'shop.example')->is_primary)->toBeTrue();
    });

    expect(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(1)
        ->and(sdTrail())->toBe(array_map(
            fn (string $action): array => ['action' => $action, 'actor_label' => $member->email, 'site_id' => 1],
            ['tenancy.domain.attached', 'tenancy.domain.verified', 'tenancy.domain.https_requested', 'tenancy.domain.primary_changed'],
        ));
})->with(['owner', 'admin']);

it('audits a removal', function (): void {
    $member = sdMember(1, 'owner');

    sdOnSite($member, function () use ($member): void {
        app(SiteDomains::class)->attach($member, 'shop.example');
        expect(app(SiteDomains::class)->remove($member, 'shop.example'))->toEqualCanonicalizing(['shop.example', 'www.shop.example']);
    });

    expect(sdCustomDomains())->toBe(0)
        ->and(array_column(sdTrail(), 'action'))->toBe(['tenancy.domain.attached', 'tenancy.domain.removed']);
});

it('refuses a member without domains.manage, changing nothing', function (string $what): void {
    $owner = sdMember(1, 'owner');
    sdOnSite($owner, fn () => app(SiteDomains::class)->attach($owner, 'kept.example'));
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');

    $editor = sdMember(1, 'editor');

    expect(fn () => sdOnSite($editor, fn () => match ($what) {
        'attach' => app(SiteDomains::class)->attach($editor, 'shop.example'),
        'start a check' => app(SiteDomains::class)->startCheck($editor, 'kept.example'),
        'finish a check' => app(SiteDomains::class)->finishCheck($editor, 'kept.example', 'token'),
        'https' => app(SiteDomains::class)->enableHttps($editor, 'kept.example'),
        'primary' => app(SiteDomains::class)->makePrimary($editor, 'kept.example'),
        'remove' => app(SiteDomains::class)->remove($editor, 'kept.example'),
        'switch spelling' => app(SiteDomains::class)->chooseRunningSpelling($editor, 'www.kept.example'),
    }))->toThrow(AuthorizationException::class);

    expect(sdCustomDomains())->toBe(2)->and(sdTrail())->toBe([]);
})->with(['attach', 'start a check', 'finish a check', 'https', 'primary', 'remove', 'switch spelling']);

it('refuses a member of another site: the permission counts only where it was granted', function (): void {
    $ownerOfB = sdMember(2, 'owner');

    expect(fn () => sdOnSite($ownerOfB, fn () => app(SiteDomains::class)->attach($ownerOfB, 'shop.example'), site: 1))
        ->toThrow(AuthorizationException::class);

    expect(sdCustomDomains())->toBe(0);
});

it('locks every domain change while staff are signed in as a member', function (string $what): void {
    $owner = sdMember(1, 'owner');
    sdOnSite($owner, fn () => app(SiteDomains::class)->attach($owner, 'kept.example'));
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');

    expect(fn () => sdOnSite($owner, fn () => match ($what) {
        'attach' => app(SiteDomains::class)->attach($owner, 'shop.example'),
        'start a check' => app(SiteDomains::class)->startCheck($owner, 'kept.example'),
        'finish a check' => app(SiteDomains::class)->finishCheck($owner, 'kept.example', 'token'),
        'https' => app(SiteDomains::class)->enableHttps($owner, 'kept.example'),
        'primary' => app(SiteDomains::class)->makePrimary($owner, 'kept.example'),
        'remove' => app(SiteDomains::class)->remove($owner, 'kept.example'),
        'switch spelling' => app(SiteDomains::class)->chooseRunningSpelling($owner, 'www.kept.example'),
    }, support: true))->toThrow(AuthorizationException::class, __('admin.support.locked'));

    expect(sdCustomDomains())->toBe(2)->and(sdTrail())->toBe([]);
})->with(['attach', 'start a check', 'finish a check', 'https', 'primary', 'remove', 'switch spelling']);

it('lets platform staff who manage sites change a site\'s domains from the console', function (): void {
    $staff = sdStaff('super_admin');
    $site = Site::query()->findOrFail(2);
    $this->dns->pointHere('shop.example');

    auth()->login($staff);
    $domains = app(SiteDomains::class);
    $domains->attach($staff, 'shop.example', site: $site);
    $token = $domains->startCheck($staff, 'shop.example', $site);
    sdAnswer();
    expect($domains->finishCheck($staff, 'shop.example', $token, $site)?->verified())->toBeTrue();

    expect(app(SiteResolver::class)->resolve('shop.example')?->siteId)->toBe(2)
        ->and(sdTrail())->toBe([
            ['action' => 'tenancy.domain.attached', 'actor_label' => $staff->email, 'site_id' => 2],
            ['action' => 'tenancy.domain.verified', 'actor_label' => $staff->email, 'site_id' => 2],
            ['action' => 'tenancy.domain.https_requested', 'actor_label' => $staff->email, 'site_id' => 2],
        ]);
});

it('refuses platform staff without platform.sites.manage, and a website\'s owner on the console path', function (string $who): void {
    $actor = $who === 'support staff' ? sdStaff('support') : sdMember(1, 'owner');
    $site = Site::query()->findOrFail(1);

    auth()->login($actor);

    expect(fn () => app(SiteDomains::class)->attach($actor, 'shop.example', site: $site))
        ->toThrow(AuthorizationException::class);

    expect(sdCustomDomains())->toBe(0)->and(sdTrail())->toBe([]);
})->with(['support staff', 'a website owner']);

it('tells the site that loses a contested domain, in its own trail', function (): void {
    $ownerA = sdMember(1, 'owner');
    $ownerB = sdMember(2, 'owner');
    $this->dns->pointHere('shop.example');

    sdOnSite($ownerA, fn () => app(SiteDomains::class)->attach($ownerA, 'shop.example'));
    sdCheck($ownerA, 'shop.example');

    $this->dns->txt['_site-verification.shop.example'] = [app(OwnershipProof::class)->recordValue(2, 'shop.example')];

    sdOnSite($ownerB, fn () => app(SiteDomains::class)->attach($ownerB, 'shop.example'), site: 2);
    expect(sdCheck($ownerB, 'shop.example', site: 2)?->evictedSiteIds)->toBe([1]);

    expect(array_slice(sdTrail(), -1))->toBe([
        ['action' => 'tenancy.domain.taken_over', 'actor_label' => $ownerB->email, 'site_id' => 1],
    ]);
});

it('leaves no trail for a refused change', function (): void {
    $owner = sdMember(1, 'owner');

    expect(fn () => sdOnSite($owner, fn () => app(SiteDomains::class)->attach($owner, 'other.platform.test')))
        ->toThrow(DomainChangeRejectedException::class);

    expect(sdTrail())->toBe([]);
});

// ── A check in two requests: asked on the queue, written by the member ──────────────────────

it('names the member, their address and nobody else on every row a check writes', function (): void {
    $member = sdMember(1, 'owner');
    $this->dns->pointHere('shop.example');
    sdOnSite($member, fn () => app(SiteDomains::class)->attach($member, 'shop.example'));
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    request()->server->set('REMOTE_ADDR', '198.51.100.7');

    sdCheck($member, 'shop.example');

    $rows = DB::connection('pgsql_admin')->table('audit_logs')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['tenancy.domain.verified', 'tenancy.domain.https_requested']);
    foreach ($rows as $row) {
        expect($row)->site_id->toBe(1)->actor_id->toBe($member->id)->actor_label->toBe($member->email)
            ->ip_address->toBe('198.51.100.7')
            ->impersonator_id->toBeNull()->impersonator_label->toBeNull()->support_session_ulid->toBeNull();
    }
    expect(json_decode($rows[0]->meta, true))->toBe(['hostname' => 'shop.example', 'took_over_from' => 0])
        ->and(json_decode($rows[1]->meta, true))->toBe(['hostnames' => ['shop.example']]);
});

it('asks who the actor is again before writing the answers', function (string $change): void {
    $member = sdMember(1, 'owner');
    $this->dns->pointHere('shop.example');
    sdOnSite($member, fn () => app(SiteDomains::class)->attach($member, 'shop.example'));
    $token = sdOnSite($member, fn () => app(SiteDomains::class)->startCheck($member, 'shop.example'));
    sdAnswer();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');

    if ($change === 'lost the permission') {
        app(Tenancy::class)->enter(1, fn () => $member->syncRoles([]));
        app(TeamContext::class)->forget();
        $member = $member->fresh();
    }

    expect(fn () => sdOnSite($member, fn () => app(SiteDomains::class)->finishCheck($member, 'shop.example', $token), support: $change === 'is staff signed in for support'))
        ->toThrow(AuthorizationException::class);

    expect(DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->value('verified_at'))->toBeNull()
        ->and(sdTrail())->toBe([]);
})->with(['lost the permission', 'is staff signed in for support']);

it('starts no check of a name the site does not have, its platform subdomain included', function (string $name): void {
    $ownerB = sdMember(2, 'owner');
    sdOnSite($ownerB, fn () => app(SiteDomains::class)->attach($ownerB, 'shop.example'), site: 2);
    $owner = sdMember(1, 'owner');

    expect(fn () => sdOnSite($owner, fn () => app(SiteDomains::class)->startCheck($owner, $name)))
        ->toThrow(DomainChangeRejectedException::class, 'not_found');
    Queue::assertNotPushed(ProbeDomain::class);
})->with(['shop.example', 'a.test']);

it('gives a check\'s answers only to the site, name and token they were asked for', function (): void {
    $ownerA = sdMember(1, 'owner');
    $ownerB = sdMember(2, 'owner');
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '2'])->assertSuccessful();
    $this->dns->pointHere('shop.example', 'other.example');
    foreach ([[$ownerA, 1, 'shop.example'], [$ownerA, 1, 'other.example'], [$ownerB, 2, 'shop.example']] as [$owner, $site, $name]) {
        sdOnSite($owner, fn () => app(SiteDomains::class)->attach($owner, $name), $site);
    }
    $token = sdOnSite($ownerA, fn () => app(SiteDomains::class)->startCheck($ownerA, 'shop.example'));
    sdAnswer();
    $take = fn (User $owner, int $site, string $name, string $with): ?DomainCheck => sdOnSite($owner, fn () => app(SiteDomains::class)->finishCheck($owner, $name, $with), $site);

    expect($take($ownerB, 2, 'shop.example', $token))->toBeNull()
        ->and($take($ownerA, 1, 'other.example', $token))->toBeNull()
        ->and($take($ownerA, 1, 'shop.example', 'unknown'))->toBeNull()
        ->and($take($ownerA, 1, 'shop.example', $token)?->status)->toBe('needs_proof')
        // Nor does the outcome kept for a second look reach anyone else.
        ->and($take($ownerB, 2, 'shop.example', $token))->toBeNull()
        ->and($take($ownerA, 1, 'other.example', $token))->toBeNull()
        ->and($take($ownerA, 1, 'shop.example', 'unknown'))->toBeNull();
});

it('answers a second look with the same outcome and writes nothing for it, until the token is too old', function (array $pointed, string $status, ?string $twin): void {
    $member = sdMember(1, 'owner');
    $this->dns->pointHere(...$pointed);
    sdOnSite($member, fn () => app(SiteDomains::class)->attach($member, 'shop.example'));
    $token = sdOnSite($member, fn () => app(SiteDomains::class)->startCheck($member, 'shop.example'));
    sdAnswer();
    $finish = fn (): ?DomainCheck => sdOnSite($member, fn () => app(SiteDomains::class)->finishCheck($member, 'shop.example', $token));
    $rows = fn (): array => DB::connection('pgsql_admin')->table('domains')->where('kind', 'custom')->orderBy('id')->get()->all();

    $first = $finish();
    [$written, $trail] = [$rows(), sdTrail()];
    expect($first?->status)->toBe($status)->and($first?->twin?->status)->toBe($twin);

    $this->travel(5)->seconds();
    $second = $finish();
    expect($second?->status)->toBe($status)->and($second?->twin?->status)->toBe($twin)
        ->and($second?->txtValue)->toBe($first?->txtValue)
        ->and($rows())->toEqual($written)->and(sdTrail())->toBe($trail);

    // A job that breaks after its answers were used changes nothing either.
    Queue::pushed(ProbeDomain::class)->last()->failed(null);
    expect($finish()?->status)->toBe($status);

    $this->travel(121)->seconds();
    expect($finish())->toBeNull();
})->with([
    'pointed here' => [['shop.example', 'www.shop.example'], 'verified', 'verified'],
    'not pointed' => [[], 'not_pointing', 'not_pointing'],
]);

it('keeps no outcome for a second look when what the first one wrote was rolled back', function (): void {
    $member = sdMember(1, 'owner');
    $this->dns->pointHere('shop.example');
    sdOnSite($member, fn () => app(SiteDomains::class)->attach($member, 'shop.example'));
    $token = sdOnSite($member, fn () => app(SiteDomains::class)->startCheck($member, 'shop.example'));
    sdAnswer();

    expect(fn () => sdOnSite($member, function () use ($member, $token): never {
        expect(app(SiteDomains::class)->finishCheck($member, 'shop.example', $token)?->status)->toBe('verified');
        throw new RuntimeException('the request broke');
    }))->toThrow(RuntimeException::class, 'the request broke');

    expect(sdOnSite($member, fn () => app(SiteDomains::class)->finishCheck($member, 'shop.example', $token)))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('domains')->where('hostname', 'shop.example')->value('verified_at'))->toBeNull();
});

it('never takes a name back on answers about a row that was removed and added again', function (): void {
    $ownerA = sdMember(1, 'owner');
    $ownerB = sdMember(2, 'owner');
    $this->dns->pointHere('shop.example', 'www.shop.example');
    $prove = function (int $site): void {
        foreach (['shop.example', 'www.shop.example'] as $host) {
            $this->dns->txt['_site-verification.'.$host] = [app(OwnershipProof::class)->recordValue($site, $host)];
        }
    };
    $prove(1);
    sdOnSite($ownerA, fn () => app(SiteDomains::class)->attach($ownerA, 'shop.example'));
    $token = sdOnSite($ownerA, fn () => app(SiteDomains::class)->startCheck($ownerA, 'shop.example'));
    sdAnswer();

    $prove(2);
    sdOnSite($ownerB, fn () => app(SiteDomains::class)->attach($ownerB, 'shop.example'), site: 2);
    expect(sdCheck($ownerB, 'shop.example', site: 2)?->evictedSiteIds)->toBe([1]);
    sdOnSite($ownerA, fn () => app(SiteDomains::class)->attach($ownerA, 'shop.example'));
    $trail = sdTrail();

    $late = sdOnSite($ownerA, fn () => app(SiteDomains::class)->finishCheck($ownerA, 'shop.example', $token));

    $verified = fn (int $site): mixed => DB::connection('pgsql_admin')->table('domains')->where('site_id', $site)->where('hostname', 'shop.example')->value('verified_at');
    expect($verified(2))->not->toBeNull()->and($verified(1))->toBeNull()
        ->and(sdTrail())->toBe($trail)
        ->and($late?->status)->toBe('dns_unknown')->and($late?->evictedSiteIds)->toBe([]);
});
