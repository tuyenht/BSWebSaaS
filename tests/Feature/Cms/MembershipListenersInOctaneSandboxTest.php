<?php

use App\Modules\Cms\Actions\InviteMemberWithCategories;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\AcceptInvitation;
use App\Modules\Rbac\Actions\RevokeRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Events\CustomRolePermissionsAdding;
use App\Modules\Rbac\Exceptions\RoleChangeRejectedException;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Listeners\FlushTenancyContext;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Laravel\Octane\CurrentApplication;

/*
 * Under Octane each request runs in a clone of the booted application (the sandbox), but the event
 * dispatcher keeps building listeners from the application it was booted with. A listener that takes
 * a per-request service in its constructor therefore gets one that knows nothing of the request: no
 * current website. Joining a website, changing a custom role and leaving a website all depend on
 * such listeners. The requests here are run as Octane's Worker runs them.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
});

/**
 * $work inside site 1, in a fresh sandbox of the base application made current as Octane's Worker
 * does; the base is current again after it.
 *
 * @template T
 *
 * @param  Closure(Application): T  $work
 * @return T
 */
function mloRequest(Closure $work): mixed
{
    $base = app();
    $base->forgetScopedInstances();
    CurrentApplication::set($sandbox = clone $base);

    try {
        return $sandbox->make(Tenancy::class)->enter(1, fn (): mixed => $work($sandbox));
    } finally {
        $sandbox->flush();
        CurrentApplication::set($base);
    }
}

function mloRole(string $name): Role
{
    return app(Tenancy::class)->enter(1, function () use ($name): Role {
        $template = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $template['level'], 'is_system' => true])->save();
        $role->syncPermissions($template['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $template['permissions']);

        return $role;
    });
}

function mloMember(string $name): User
{
    $role = mloRole($name);
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => $user->assignRole($role));

    return $user;
}

function mloCategory(string $name): Taxonomy
{
    return app(Tenancy::class)->enter(1, fn (): Taxonomy => app(CreateTaxonomy::class)->handle('post_cat', null, new TaxonomyData(names: ['vi' => $name])));
}

function mloLimit(User $user, Taxonomy $category): void
{
    app(Tenancy::class)->enter(1, fn () => MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]));
}

/** @return list<int> */
function mloLimits(User $user): array
{
    return array_map('intval', DB::connection('pgsql_admin')->table('member_category_scopes')
        ->where('site_id', 1)->where('user_id', $user->id)->orderBy('taxonomy_id')->pluck('taxonomy_id')->all());
}

it('lets an invited person join from the request sandbox, limited as the invitation says', function (): void {
    $owner = mloMember('owner');
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'rbac.category_scopes', 'value' => true]));
    $news = mloCategory('Tin tức');
    $author = mloRole('author');
    $this->actingAs($owner->fresh());
    $issued = app(Tenancy::class)->enter(1, fn () => app(InviteMemberWithCategories::class)->handle($owner->fresh(), 'moi@example.test', [$author], null, [$news->id]));
    auth()->logout();

    $user = mloRequest(fn (Application $sandbox): User => $sandbox->make(AcceptInvitation::class)->withNewAccount($issued->token, 'An', 'Mat-khau-rat-manh-2026'));

    expect(mloLimits($user))->toBe([$news->id]);
});

it('checks a custom role\'s new permissions from the request sandbox against the actor\'s own limits', function (): void {
    $free = mloMember('editor');
    $limited = mloMember('editor');
    mloLimit($limited, mloCategory('Tin tức'));
    $role = mloRole('author');
    $add = fn (User $actor) => mloRequest(fn () => event(new CustomRolePermissionsAdding($actor->fresh(), $role, ['media.view'], ['media.view', 'entries.create'])));

    $add($free);
    expect(fn () => $add($limited))->toThrow(RoleChangeRejectedException::class);
});

it('clears a member\'s limits when they leave the website from the request sandbox', function (): void {
    $owner = mloMember('owner');
    $member = mloMember('author');
    mloLimit($member, mloCategory('Tin tức'));
    $role = mloRole('author');
    $this->actingAs($owner->fresh());

    mloRequest(fn (Application $sandbox) => $sandbox->make(RevokeRole::class)->handle($owner->fresh(), $member->fresh(), $role));

    expect(mloLimits($member))->toBe([]);
});

it('clears the request\'s own website at the end of an Octane operation', function (): void {
    $base = app();
    $base->forgetScopedInstances();
    CurrentApplication::set($sandbox = clone $base);
    try {
        $sandbox->make(CurrentSite::class)->setId(1);
        $base->make(FlushTenancyContext::class)->handle();
        expect($sandbox->make(CurrentSite::class)->hasId())->toBeFalse();
    } finally {
        $sandbox->flush();
        CurrentApplication::set($base);
    }
});

it('registers by class name no synchronous listener or observer whose constructor classes include a per-request service', function (): void {
    // Not seen here: a dependency typed as an interface, wildcard listeners, and closures.
    $scoped = (new ReflectionProperty(app(), 'scopedInstances'))->getValue(app());
    expect($scoped)->toContain(CurrentSite::class);

    // the per-request service $class would be built with, at any depth, or null
    $holds = function (string $class, array $seen = []) use (&$holds, $scoped): ?string {
        if (in_array($class, $scoped, true)) {
            return $class;
        }
        if (in_array($class, $seen, true) || ! class_exists($class) || ! str_starts_with($class, 'App\\')) {
            return null;
        }
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && ($found = $holds($type->getName(), [...$seen, $class])) !== null) {
                return $found;
            }
        }

        return null;
    };

    $checked = 0;
    $faults = [];
    foreach (app('events')->getRawListeners() as $event => $listeners) {
        foreach ($listeners as $listener) {
            $class = is_array($listener) ? ($listener[0] ?? null) : $listener;
            if (! is_string($class)) {
                continue; // a closure or an object: it resolves what it needs when it runs
            }
            $class = strtok($class, '@');
            // a queued listener's handle() runs on an instance the queue worker builds for the job
            if (! str_starts_with($class, 'App\\') || is_subclass_of($class, ShouldQueue::class)) {
                continue;
            }
            $checked++;
            if (($service = $holds($class)) !== null) {
                $faults[] = "{$class} takes {$service} (on {$event})";
            }
        }
    }

    expect($checked)->toBeGreaterThan(10)
        ->and(array_values(array_unique($faults)))->toBe([]);
});
