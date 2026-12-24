<?php

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Actions\RecoverSiteOwner;
use App\Modules\Rbac\Actions\RevokeRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

/*
 * Two owners change the roles of one member at the same moment: one takes the member's role away, the
 * other gives another role in its place. Every such change takes the lock on the person, then the role
 * row, then the member's category limits, so the second waits for the first and both are saved. A
 * removal that locked the role row without the person would hold that row and wait for the limits, while
 * the replacement held the limits and waited for the row: PostgreSQL stops one of the two (40P01).
 *
 * The removal runs in a PHP process of its own and stops just after its role row is deleted. Ours starts
 * only then (an advisory mark the other process takes), and the other goes on only once Postgres shows
 * ours waiting on it, so no sleep decides the order. Each side gives up after 20 s.
 */

const MRL_MARK = 7_204_883;

beforeEach(function (): void {
    mrlReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    [$this->first, $this->second, $this->member] = User::factory()->count(3)->create()->all();
    $this->roles = app(Tenancy::class)->enter(1, function (): array {
        $roles = [];
        foreach (['owner', 'admin', 'editor', 'author', 'viewer'] as $name) {
            $template = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
            $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
            $role->forceFill(['level' => $template['level'], 'is_system' => true])->save();
            $role->syncPermissions($template['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $template['permissions']);
            $roles[$name] = $role;
        }
        $this->first->assignRole($roles['owner']);
        $this->second->assignRole($roles['owner']);
        $this->member->assignRole($roles['editor']);

        return $roles;
    });
    app(TeamContext::class)->forget();
});

afterEach(function (): void {
    mrlReset();
});

function mrlReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs, users restart identity cascade');
}

/**
 * The other process: as user $argv[2] it takes role $argv[4] from user $argv[3] on website 1. Right after
 * the role row is deleted it takes the mark $argv[5] and waits until another session waits on it. With a
 * role $argv[6] it gives that one first, in the same transaction, as a change of role is saved. Prints
 * the SQLSTATE it was stopped with (null: saved) and whether it held.
 */
const MRL_REMOVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $actor, $member, $role, $mark] = $argv;
    $give = (int) ($argv[6] ?? 0);
    $held = false;
    Illuminate\Support\Facades\DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$held, $mark): void {
        if ($held || ! str_starts_with($query->sql, 'delete from "model_has_roles"')) {
            return;
        }
        $held = true;
        $query->connection->select('select pg_advisory_xact_lock(?)', [(int) $mark]);
        $query->connection->statement(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'nobody ever waited on the removal';
            END $$
            SQL);
    });
    $stopped = null;
    try {
        app(App\Modules\Tenancy\Context\Tenancy::class)->enter(1, function () use ($actor, $member, $role, $give): void {
            $actor = App\Modules\Identity\Models\User::query()->findOrFail((int) $actor);
            $member = App\Modules\Identity\Models\User::query()->findOrFail((int) $member);
            if ($give !== 0) {
                app(App\Modules\Rbac\Actions\AssignRole::class)->handle($actor, $member, App\Modules\Rbac\Models\Role::query()->findOrFail($give));
            }
            app(App\Modules\Rbac\Actions\RevokeRole::class)->handle($actor, $member, App\Modules\Rbac\Models\Role::query()->findOrFail((int) $role));
        });
    } catch (PDOException $e) { // a refused statement, or the deadlock Laravel makes its own exception of
        $stopped = (string) (($e->getPrevious() ?? $e)->getCode());
    }
    echo json_encode(['stopped' => $stopped, 'held' => $held]);
    PHP;

/**
 * Starts the removal and, once its role row is deleted and not yet committed, runs $ours here. What each
 * side was stopped with: a SQLSTATE, or null when it was saved.
 *
 * @param  list<string>  $args  the removal's arguments after the base path, the mark left out
 * @return array{ours: string|null, removal: mixed}
 */
function mrlRace(array $args, Closure $ours): array
{
    $removal = new Process([PHP_BINARY, '-r', MRL_REMOVAL, '--', base_path(), ...array_slice($args, 0, 3), (string) MRL_MARK, ...array_slice($args, 3)]);
    $removal->setTimeout(60);
    $removal->start();
    try {
        try {
            DB::statement(sprintf(<<<'SQL'
                DO $$
                BEGIN
                    FOR i IN 1..2000 LOOP
                        IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                            RETURN;
                        END IF;
                        PERFORM pg_sleep(0.01);
                    END LOOP;
                    RAISE EXCEPTION 'the removal never deleted its role row';
                END $$
                SQL, MRL_MARK));
        } catch (QueryException $e) {
            $removal->wait();

            throw new RuntimeException('The removal never deleted its role row: '.$removal->getOutput().$removal->getErrorOutput(), 0, $e);
        }
        $stopped = null;
        try {
            $ours();
        } catch (PDOException $e) {
            $stopped = (string) (($e->getPrevious() ?? $e)->getCode());
        }
        $removal->wait();
    } finally {
        if ($removal->isRunning()) {
            $removal->stop(0);
        }
    }

    return ['ours' => $stopped, 'removal' => json_decode($removal->getOutput(), true) ?? $removal->getOutput().$removal->getErrorOutput()];
}

/** @return list<string> the member's roles on website 1, committed */
function mrlRoles(User $member): array
{
    return DB::connection('pgsql_admin')->table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
        ->where('m.model_id', $member->id)->where('m.site_id', 1)->orderBy('r.name')->pluck('r.name')->all();
}

it('saves both when one owner takes a member\'s role away while another gives a role in its place', function (): void {
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id],
        // one transaction, the new role first, as the members screen saves a change of role
        fn () => app(Tenancy::class)->enter(1, function (): void {
            $actor = User::query()->findOrFail($this->second->id);
            $member = User::query()->findOrFail($this->member->id);
            app(AssignRole::class)->handle($actor, $member, Role::query()->findOrFail($this->roles['viewer']->id));
            app(RevokeRole::class)->handle($actor, $member, Role::query()->findOrFail($this->roles['editor']->id));
        }));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe(['viewer']);
});

it('removes a member whose role someone else is changing at that moment, the new role too', function (string $road): void {
    enableMembers();
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id, (string) $this->roles['viewer']->id],
        fn () => app(Tenancy::class)->enter(1, function () use ($road): void {
            $page = Livewire::actingAs($this->second->fresh())->test(Index::class);
            match ($road) {
                'one member' => $page->call('askRemove', $this->member->ulid)->call('confirmRemove'),
                'ticked members' => $page->call('togglePick', [$this->member->ulid])->call('askRemovePicked')->call('confirmRemove'),
            };
        }));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe([]);
})->with(['one member', 'ticked members']);

it('leaves the member exactly the roles saved last when two people replace their role at once', function (): void {
    enableMembers();
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id, (string) $this->roles['viewer']->id],
        fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($this->second->fresh())->test(Index::class)
            ->call('openPanel', $this->member->ulid)->set('panelRoles', ['author'])->call('saveRoles')->assertSet('panelError', '')));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe(['author']);
});

it('leaves a member removed when someone was saving new roles for them at that moment', function (string $road): void {
    enableMembers();
    $said = null;
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id],
        function () use ($road, &$said): void {
            app(Tenancy::class)->enter(1, function () use ($road, &$said): void {
                $page = Livewire::actingAs($this->second->fresh())->test(Index::class);
                match ($road) {
                    'one member' => $page->call('openPanel', $this->member->ulid)->set('panelRoles', ['author'])->call('saveRoles'),
                    'ticked members' => $page->call('togglePick', [$this->member->ulid])->call('openBulkPanel')->set('panelRoles', ['author'])->call('saveRoles'),
                };
                $said = $page->get('toast');
            });
        });

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe([])
        ->and($said)->toBe(__('admin.member_not_found'));
})->with(['one member', 'ticked members']);

it('says who was removed when several ticked members were to change, changes nobody and keeps the others ticked', function (): void {
    enableMembers();
    $other = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => $other->assignRole($this->roles['editor']));
    // the one removed is the later of the two: the first was already given the new role by then
    $race = mrlRace([(string) $this->first->id, (string) $other->id, (string) $this->roles['editor']->id],
        fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($this->second->fresh())->test(Index::class)
            ->call('togglePick', [$this->member->ulid, $other->ulid])->call('openBulkPanel')->set('panelRoles', ['author'])->call('saveRoles')
            ->assertSet('toast', __('admin.members.bulk_gone', ['name' => $other->name]))
            ->assertSet('picked', [$this->member->ulid])));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($other))->toBe([])
        ->and(mrlRoles($this->member))->toBe(['editor']);
});

it('changes nothing on a member raised to the actor\'s own level at that moment', function (string $road): void {
    enableMembers();
    app(Tenancy::class)->enter(1, fn () => $this->second->fresh()->syncRoles([$this->roles['admin']]));
    $said = null;
    // the request names the role given meanwhile, so nothing it asks for touches that role itself
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id, (string) $this->roles['admin']->id],
        function () use ($road, &$said): void {
            app(Tenancy::class)->enter(1, function () use ($road, &$said): void {
                $page = Livewire::actingAs($this->second->fresh())->test(Index::class);
                $said = match ($road) {
                    'one member' => $page->call('openPanel', $this->member->ulid)->set('panelRoles', ['admin', 'viewer'])->call('saveRoles')->get('toast'),
                    'ticked members' => $page->call('togglePick', [$this->member->ulid])->call('openBulkPanel')->set('panelRoles', ['admin', 'viewer'])->call('saveRoles')->get('toast'),
                    'undo' => $page->set('undoRoles', ['ulid' => $this->member->ulid, 'roles' => ['admin', 'viewer']])->call('undo')->get('toast'),
                };
            });
        });

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe(['admin'])
        ->and($said)->toBe(__('admin.members.cannot_touch'));
})->with(['one member', 'ticked members', 'undo']);

it('names the ticked member raised to the actor\'s own level, changes nobody and leaves the panel to save the others', function (): void {
    enableMembers();
    app(Tenancy::class)->enter(1, fn () => $this->second->fresh()->syncRoles([$this->roles['admin']]));
    $other = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => $other->assignRole($this->roles['editor']));
    $race = mrlRace([(string) $this->first->id, (string) $other->id, (string) $this->roles['editor']->id, (string) $this->roles['admin']->id],
        fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($this->second->fresh())->test(Index::class)
            ->call('togglePick', [$this->member->ulid, $other->ulid])->call('openBulkPanel')->set('panelRoles', ['author'])->call('saveRoles')
            ->assertSet('panelError', __('admin.members.bulk_raised', ['names' => $other->name]))
            ->assertSet('panelBulk', true)));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($other))->toBe(['admin'])
        ->and(mrlRoles($this->member))->toBe(['editor']);
});

it('says the person is gone when «Hoàn tác» comes while they are being removed', function (): void {
    enableMembers();
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id],
        fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($this->second->fresh())->test(Index::class)
            ->set('undoRoles', ['ulid' => $this->member->ulid, 'roles' => ['viewer']])->call('undo')
            ->assertSet('toast', __('admin.member_not_found'))));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]])
        ->and(mrlRoles($this->member))->toBe([]);
});

it('gives back the roles the change really replaced, not those shown when it began', function (): void {
    enableMembers();
    $race = mrlRace([(string) $this->first->id, (string) $this->member->id, (string) $this->roles['editor']->id, (string) $this->roles['viewer']->id],
        fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($this->second->fresh())->test(Index::class)
            ->call('openPanel', $this->member->ulid)->set('panelRoles', ['author'])->call('saveRoles')
            ->assertSet('undoRoles', ['ulid' => $this->member->ulid, 'roles' => ['viewer']])));

    expect($race)->toBe(['ours' => null, 'removal' => ['stopped' => null, 'held' => true]]);
});

it('takes the person, then the role row, then the category limits, whether a role is given, taken away or a site is given back', function (string $road): void {
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps): void {
        $step = match (true) {
            str_contains($query->sql, 'pg_advisory_xact_lock') => strtok((string) ($query->bindings[0] ?? ''), ':'),
            preg_match('/^(insert into|delete from) "model_has_roles"/', $query->sql) === 1 => 'role row',
            default => null,
        };
        if ($step !== null) {
            $steps[] = $step;
        }
    });

    $operator = $road === 'recover' ? User::factory()->create() : null;
    if ($operator !== null) {
        app(PlatformStaffRoster::class)->setRole($operator, 'super_admin');
    }
    $steps = [];
    app(Tenancy::class)->enter(1, fn () => match ($road) {
        'give' => app(AssignRole::class)->handle($this->first->fresh(), $this->member->fresh(), $this->roles['viewer']),
        'take away' => app(RevokeRole::class)->handle($this->first->fresh(), $this->member->fresh(), $this->roles['editor']),
        'recover' => app(RecoverSiteOwner::class)->handle($operator, $this->member->fresh(), 'Chủ cũ mất hộp thư'),
    });

    expect($steps)->toBe(['person-roles', 'role row', 'category_scopes']);
})->with(['give', 'take away', 'recover']);
