<?php

use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Bridge\AccessToken as AccessTokenEntity;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCode as AuthCodeEntity;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\ClientRepository as ClientEntityRepository;
use Laravel\Passport\Bridge\RefreshToken as RefreshTokenEntity;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Console\PurgeCommand;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/*
 * The storage of MCP connections. oauth_clients, oauth_auth_codes, oauth_access_tokens and
 * oauth_refresh_tokens are Laravel Passport's tables: platform-wide, no row security, the app role given
 * only what Passport does at runtime. mcp_grants says which website an application may work in, for whom and
 * how far: a website table, row security forced, one application for one website. The MCP module serves them;
 * Passport's provider is not loaded and no address of Passport or of the MCP package is open.
 */

const MCP_OAUTH_MIGRATION = 'migrations/2153_01_01_000000_create_oauth_tables.php';
const MCP_GRANTS_MIGRATION = 'migrations/2154_01_01_000000_create_mcp_grants_table.php';
const MCP_TRADED_MIGRATION = 'migrations/2156_01_01_000000_add_code_traded_at_to_mcp_grants.php';
const MCP_TABLES = ['oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'mcp_grants'];

beforeEach(function (): void {
    seedTenancy();
    // platform-wide tables, which seedTenancy leaves alone: codes, tokens and grants go with the clients
    DB::connection('pgsql_admin')->table('oauth_clients')->delete();
});

/** @return array<string, array<string, mixed>> */
function mcpShape(): array
{
    $db = DB::connection('pgsql_admin');
    $shape = [];

    foreach (MCP_TABLES as $table) {
        $shape[$table] = [
            'exists' => $db->scalar('select to_regclass(?) is not null', ["public.{$table}"]),
            'rls' => (array) $db->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = ? and relkind = 'r'", [$table]),
            'policies' => collect($db->select('select policyname, permissive, cmd, qual, with_check from pg_policies where tablename = ? order by policyname', [$table]))->map(fn ($r): array => (array) $r)->all(),
            'grants' => collect($db->select("select privilege_type from information_schema.role_table_grants where table_name = ? and grantee = 'app_user' order by privilege_type", [$table]))->pluck('privilege_type')->all(),
            'updatable' => collect($db->select("select column_name from information_schema.role_column_grants where table_name = ? and grantee = 'app_user' and privilege_type = 'UPDATE' order by column_name", [$table]))->pluck('column_name')->all(),
            'constraints' => collect($db->select('select conname, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = to_regclass(?) order by conname', ["public.{$table}"]))->pluck('def', 'conname')->all(),
            'indexes' => collect($db->select('select indexname, indexdef from pg_indexes where tablename = ? order by indexname', [$table]))->pluck('indexdef', 'indexname')->all(),
            'columns' => collect($db->select("select column_name, udt_name, is_nullable, character_maximum_length from information_schema.columns where table_schema = 'public' and table_name = ? order by ordinal_position", [$table]))->map(fn ($r): array => (array) $r)->keyBy('column_name')->all(),
        ];
    }

    return $shape;
}

/** A user row (a global table, never truncated by seedTenancy: a random email). */
function mcpUser(): int
{
    return (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'Connector', 'email' => 'mcp-'.Str::lower(Str::random(10)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** A public application on this computer, registered the way Passport does it, as the app role. */
function mcpClient(): Client
{
    return app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['http://localhost:3118/callback'], confidential: false);
}

/** @return array<string, mixed> a mcp_grants row for a raw insert */
function mcpRow(int $site, array $values = []): array
{
    return $values + [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'user_id' => $values['user_id'] ?? mcpUser(),
        'oauth_client_id' => $values['oauth_client_id'] ?? mcpClient()->id, 'scopes' => '{mcp:read}',
    ];
}

/** 80 characters, as every code and token id is. */
function mcpTokenId(): string
{
    return bin2hex(random_bytes(40));
}

/** An access token with its refresh token, both ending at $ends. */
function mcpTokens(Client $client, ?int $user, DateTimeInterface $ends, bool $revoked = false): Token
{
    $token = Passport::token()->forceFill(['id' => mcpTokenId(), 'user_id' => $user, 'client_id' => $client->id, 'scopes' => ['mcp:read'], 'revoked' => $revoked, 'expires_at' => $ends]);
    $token->save();
    Passport::refreshToken()->forceFill(['id' => mcpTokenId(), 'access_token_id' => $token->id, 'revoked' => $revoked, 'expires_at' => $ends])->save();

    return $token;
}

it('builds Passport\'s tables platform-wide with real keys, ends that cannot be missing and only the rights Passport uses', function (): void {
    $shape = mcpShape();

    foreach (['oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
        expect($shape[$table]['exists'])->toBeTrue()
            ->and($shape[$table]['rls'])->toBe(['relrowsecurity' => false, 'relforcerowsecurity' => false])
            ->and($shape[$table]['columns'])->not->toHaveKey('site_id');
    }

    expect($shape['oauth_clients']['grants'])->toBe(['INSERT', 'SELECT'])
        ->and($shape['oauth_clients']['updatable'])->toBe(['revoked', 'updated_at'])
        ->and($shape['oauth_auth_codes']['grants'])->toBe(['DELETE', 'INSERT', 'SELECT'])
        ->and($shape['oauth_auth_codes']['updatable'])->toBe(['revoked'])
        ->and($shape['oauth_access_tokens']['grants'])->toBe(['DELETE', 'INSERT', 'SELECT'])
        ->and($shape['oauth_access_tokens']['updatable'])->toBe(['revoked', 'updated_at'])
        ->and($shape['oauth_refresh_tokens']['grants'])->toBe(['DELETE', 'INSERT', 'SELECT'])
        ->and($shape['oauth_refresh_tokens']['updatable'])->toBe(['revoked']);

    expect($shape['oauth_auth_codes']['constraints'])->toMatchArray([
        'oauth_auth_codes_user_id_foreign' => 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
        'oauth_auth_codes_client_id_foreign' => 'FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE',
    ])->and($shape['oauth_access_tokens']['constraints'])->toMatchArray([
        'oauth_access_tokens_user_id_foreign' => 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
        'oauth_access_tokens_client_id_foreign' => 'FOREIGN KEY (client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE',
    ])->and($shape['oauth_refresh_tokens']['constraints'])->toMatchArray([
        'oauth_refresh_tokens_access_token_id_foreign' => 'FOREIGN KEY (access_token_id) REFERENCES oauth_access_tokens(id) ON DELETE CASCADE',
    ]);

    $indexes = array_merge(...array_column(array_values($shape), 'indexes'));
    expect($indexes)->toMatchArray([
        'oauth_clients_owner_type_owner_id_index' => 'CREATE INDEX oauth_clients_owner_type_owner_id_index ON public.oauth_clients USING btree (owner_type, owner_id) WHERE (owner_id IS NOT NULL)',
        'oauth_clients_created_at_index' => 'CREATE INDEX oauth_clients_created_at_index ON public.oauth_clients USING btree (created_at)',
        'oauth_auth_codes_client_id_index' => 'CREATE INDEX oauth_auth_codes_client_id_index ON public.oauth_auth_codes USING btree (client_id)',
        'oauth_auth_codes_expires_at_index' => 'CREATE INDEX oauth_auth_codes_expires_at_index ON public.oauth_auth_codes USING btree (expires_at)',
        'oauth_access_tokens_client_id_index' => 'CREATE INDEX oauth_access_tokens_client_id_index ON public.oauth_access_tokens USING btree (client_id)',
        'oauth_access_tokens_user_id_index' => 'CREATE INDEX oauth_access_tokens_user_id_index ON public.oauth_access_tokens USING btree (user_id) WHERE (user_id IS NOT NULL)',
        'oauth_access_tokens_expires_at_index' => 'CREATE INDEX oauth_access_tokens_expires_at_index ON public.oauth_access_tokens USING btree (expires_at)',
        'oauth_refresh_tokens_access_token_id_index' => 'CREATE INDEX oauth_refresh_tokens_access_token_id_index ON public.oauth_refresh_tokens USING btree (access_token_id)',
        'oauth_refresh_tokens_expires_at_index' => 'CREATE INDEX oauth_refresh_tokens_expires_at_index ON public.oauth_refresh_tokens USING btree (expires_at)',
    ]);

    // every time column of all five tables is timestamptz (D11); a code or token always has an end
    $times = collect($shape)->flatMap(fn (array $t): array => array_values($t['columns']))->filter(fn (array $c): bool => str_ends_with($c['column_name'], '_at'));
    expect($times)->toHaveCount(11)
        ->and($times->pluck('udt_name')->unique()->values()->all())->toBe(['timestamptz'])
        ->and($times->where('column_name', 'expires_at')->pluck('is_nullable')->all())->toBe(['NO', 'NO', 'NO']);
});

it('has every column of Passport\'s own migrations, of the same type but for the times', function (): void {
    $db = DB::connection('pgsql_admin');
    $previous = DB::getDefaultConnection();
    $columns = fn (string $schema): array => collect($db->select(
        "select table_name, column_name, udt_name, character_maximum_length as len from information_schema.columns
         where table_schema = ? and table_name in ('oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens')",
        [$schema],
    ))->mapWithKeys(fn ($c): array => ["{$c->table_name}.{$c->column_name}" => [str_replace('timestamptz', 'timestamp', $c->udt_name), $c->len]])->sortKeys()->all();

    // run the package's migrations in a schema of their own, thrown away with the transaction
    DB::setDefaultConnection('pgsql_admin');
    $db->beginTransaction();
    try {
        $db->statement('create schema mcp_passport_check');
        $db->statement('set local search_path to mcp_passport_check');
        foreach (glob(base_path('vendor/laravel/passport/database/migrations/*.php')) ?: [] as $file) {
            (require $file)->up();
        }
        $theirs = $columns('mcp_passport_check');
        $ours = $columns('public');
    } finally {
        $db->rollBack();
        DB::setDefaultConnection($previous);
    }

    expect($theirs)->toHaveCount(30)->and($ours)->toBe($theirs);
});

it('builds mcp_grants as a website table whose rows the app can neither delete nor move', function (): void {
    $grants = mcpShape()['mcp_grants'];
    $policy = "(site_id = (NULLIF(current_setting('app.current_site_id'::text, true), ''::text))::bigint)";

    expect($grants['rls'])->toBe(['relrowsecurity' => true, 'relforcerowsecurity' => true])
        ->and($grants['policies'])->toBe([
            ['policyname' => 'mcp_grants_site_isolation', 'permissive' => 'PERMISSIVE', 'cmd' => 'ALL', 'qual' => $policy, 'with_check' => $policy],
            ['policyname' => 'mcp_grants_stop_is_final', 'permissive' => 'RESTRICTIVE', 'cmd' => 'UPDATE', 'qual' => '(revoked_at IS NULL)', 'with_check' => 'true'],
        ])
        ->and($grants['grants'])->toBe(['INSERT', 'SELECT'])
        ->and($grants['updatable'])->toBe(['code_traded_at', 'last_used_at', 'revoked_at', 'revoked_by_id', 'scopes'])
        ->and($grants['columns']['code_traded_at']['is_nullable'])->toBe('YES')
        ->and($grants['constraints'])->toMatchArray([
            'mcp_grants_ulid_unique' => 'UNIQUE (ulid)',
            'mcp_grants_oauth_client_id_unique' => 'UNIQUE (oauth_client_id)',
            'mcp_grants_site_id_foreign' => 'FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
            'mcp_grants_user_id_foreign' => 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
            'mcp_grants_oauth_client_id_foreign' => 'FOREIGN KEY (oauth_client_id) REFERENCES oauth_clients(id) ON DELETE CASCADE',
            'mcp_grants_revoked_by_id_foreign' => 'FOREIGN KEY (revoked_by_id) REFERENCES users(id) ON DELETE SET NULL',
        ])
        ->and($grants['indexes']['mcp_grants_site_id_created_at_id_index'])
        ->toBe('CREATE INDEX mcp_grants_site_id_created_at_id_index ON public.mcp_grants USING btree (site_id, created_at DESC, id DESC)');
});

it('rolls the migrations back and forward on a real database, the website table first', function (): void {
    $oauth = require database_path(MCP_OAUTH_MIGRATION);
    $grants = require database_path(MCP_GRANTS_MIGRATION);
    $traded = require database_path(MCP_TRADED_MIGRATION);
    $shape = mcpShape();
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        // the applications cannot go while the website table still names them
        expect(fn () => DB::transaction(fn () => $oauth->down()))->toThrow(QueryException::class, 'mcp_grants_oauth_client_id_foreign');

        DB::transaction(fn () => $traded->down());
        expect(mcpShape()['mcp_grants']['columns'])->not->toHaveKey('code_traded_at')
            ->and(mcpShape()['mcp_grants']['updatable'])->toBe(['last_used_at', 'revoked_at', 'revoked_by_id', 'scopes']);

        foreach ([1, 2] as $_) {    // twice is harmless
            DB::transaction(fn () => $traded->down());
            DB::transaction(fn () => $grants->down());
            DB::transaction(fn () => $oauth->down());
        }
        expect(array_column(mcpShape(), 'exists'))->toBe([false, false, false, false, false]);

        foreach ([1, 2] as $_) {
            DB::transaction(fn () => $oauth->up());
            DB::transaction(fn () => $grants->up());
            DB::transaction(fn () => $traded->up());
        }
        expect(mcpShape())->toEqual($shape);
    } finally {
        DB::transaction(fn () => $oauth->up());
        DB::transaction(fn () => $grants->up());
        DB::transaction(fn () => $traded->up());
        DB::setDefaultConnection($previous);
    }
});

it('refuses a scope outside the list, none at all, and a stopper without a stop', function (array $bad, string $constraint): void {
    $db = DB::connection('pgsql_admin');
    $row = mcpRow(1);
    if (array_key_exists('revoked_by_id', $bad)) {
        $bad['revoked_by_id'] = $row['user_id'];
    }

    expect(fn () => $db->transaction(fn () => $db->table('mcp_grants')->insert([...$row, ...$bad])))->toThrow(QueryException::class, $constraint);
    $db->table('mcp_grants')->insert($row);    // the row itself is fine
})->with([
    'a scope outside the list' => [['scopes' => '{mcp:admin}'], 'mcp_grants_scopes_check'],
    'one good and one outside the list' => [['scopes' => '{mcp:read,mcp:use}'], 'mcp_grants_scopes_check'],
    'another case' => [['scopes' => '{MCP:READ}'], 'mcp_grants_scopes_check'],
    'no scope' => [['scopes' => '{}'], 'mcp_grants_scopes_check'],
    'an empty element' => [['scopes' => '{mcp:read,NULL}'], 'mcp_grants_scopes_check'],
    'more than the list holds' => [['scopes' => '{mcp:read,mcp:read,mcp:import,mcp:redirects}'], 'mcp_grants_scopes_check'],
    'who stopped it, not when' => [['revoked_by_id' => 'the user'], 'mcp_grants_revoked_by_id_check'],
    'no scopes column' => [['scopes' => null], 'null value in column "scopes"'],
]);

it('takes all three scopes, and a stop with or without the person who made it', function (): void {
    $db = DB::connection('pgsql_admin');
    $user = mcpUser();
    $db->table('mcp_grants')->insert(mcpRow(1, ['scopes' => '{mcp:read,mcp:import,mcp:redirects}', 'user_id' => $user, 'revoked_at' => now(), 'revoked_by_id' => $user]));
    $db->table('mcp_grants')->insert(mcpRow(1, ['revoked_at' => now()]));

    expect($db->table('mcp_grants')->count())->toBe(2);
});

it('gives an application to one website for good, a stopped one too', function (): void {
    $client = mcpClient();
    $user = mcpUser();
    $connect = fn (int $site): McpGrant => app(Tenancy::class)->enter($site, fn (): McpGrant => McpGrant::query()->create([
        'user_id' => $user, 'oauth_client_id' => $client->id, 'scopes' => ['mcp:read'],
    ]));
    $grant = $connect(1);

    foreach ([1, 2] as $site) {
        expect(fn () => $connect($site))->toThrow(QueryException::class, 'mcp_grants_oauth_client_id_unique');
    }

    app(Tenancy::class)->enter(1, fn () => McpGrant::query()->findOrFail($grant->id)->forceFill(['revoked_at' => now(), 'revoked_by_id' => $user])->save());
    expect(fn () => $connect(2))->toThrow(QueryException::class, 'mcp_grants_oauth_client_id_unique');

    // the app role can neither free the application nor hand the row to another one, person or website
    $other = mcpClient();
    foreach ([
        fn () => DB::table('mcp_grants')->delete(),
        fn () => DB::table('mcp_grants')->update(['oauth_client_id' => $other->id]),
        fn () => DB::table('mcp_grants')->update(['user_id' => $user]),
        fn () => DB::table('mcp_grants')->update(['site_id' => 2]),
    ] as $write) {
        expect(fn () => app(Tenancy::class)->enter(1, $write))->toThrow(QueryException::class, 'permission denied for table mcp_grants');
    }
    expect(DB::connection('pgsql_admin')->table('mcp_grants')->pluck('site_id')->all())->toBe([1]);
});

it('changes a running connection but never a stopped one, so a stop is final', function (): void {
    $user = mcpUser();
    $grant = app(Tenancy::class)->enter(1, fn (): McpGrant => McpGrant::query()->create([
        'user_id' => $user, 'oauth_client_id' => mcpClient()->id, 'scopes' => ['mcp:read'],
    ]));
    $write = fn (array $values): int => app(Tenancy::class)->enter(1, fn (): int => DB::table('mcp_grants')->where('id', $grant->id)->update($values));

    expect($write(['last_used_at' => now()]))->toBe(1)
        ->and($write(['revoked_at' => now(), 'revoked_by_id' => $user]))->toBe(1);

    foreach ([['revoked_at' => null, 'revoked_by_id' => null], ['revoked_at' => now()->addYear()], ['scopes' => '{mcp:redirects}'], ['last_used_at' => now()]] as $values) {
        expect($write($values))->toBe(0);
    }

    $row = DB::connection('pgsql_admin')->table('mcp_grants')->where('id', $grant->id)->first();
    expect($row->revoked_at)->not->toBeNull()->and($row->scopes)->toBe('{mcp:read}')
        ->and(app(Tenancy::class)->enter(1, fn (): ?McpGrant => McpGrant::query()->find($grant->id))?->revoked_by_id)->toBe($user);
});

it('shows a website only its own connections, none without a website, and refuses writing into another', function (): void {
    $user = mcpUser();
    $made = [];
    foreach ([1, 2] as $site) {
        $made[$site] = app(Tenancy::class)->enter($site, fn (): McpGrant => McpGrant::query()->create([
            'user_id' => $user, 'oauth_client_id' => mcpClient()->id, 'scopes' => ['mcp:read'],
        ]));
        expect($made[$site]->site_id)->toBe($site)->and($made[$site]->ulid)->toHaveLength(26);
    }

    foreach ([1, 2] as $site) {
        // the raw query is filtered by the database's row security, the other by the model's scope as well
        [$raw, $model, $theirs] = app(Tenancy::class)->enter($site, fn (): array => [
            DB::table('mcp_grants')->pluck('ulid')->all(),
            McpGrant::query()->pluck('ulid')->all(),
            DB::table('mcp_grants')->where('oauth_client_id', $made[3 - $site]->oauth_client_id)->update(['revoked_at' => now()]),
        ]);
        expect($raw)->toBe([$made[$site]->ulid])->and($model)->toBe($raw)->and($theirs)->toBe(0);
    }

    // no website: nothing to read or change, and nothing can be added
    expect(DB::table('mcp_grants')->count())->toBe(0)
        ->and(McpGrant::query()->count())->toBe(0)
        ->and(DB::table('mcp_grants')->update(['revoked_at' => now()]))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('mcp_grants')->whereNotNull('revoked_at')->count())->toBe(0);
    $row = mcpRow(2);
    expect(fn () => DB::table('mcp_grants')->insert($row))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => DB::table('mcp_grants')->insert($row)))->toThrow(QueryException::class, 'row-level security');
});

it('goes with its website, its application and the person who allowed it, and forgets a deleted stopper', function (): void {
    $db = DB::connection('pgsql_admin');
    $stopper = mcpUser();
    $leaver = mcpUser();
    $client = mcpClient();
    $db->table('mcp_grants')->insert($ofWebsite = mcpRow(1));
    $db->table('mcp_grants')->insert($ofClient = mcpRow(2, ['oauth_client_id' => $client->id]));
    $db->table('mcp_grants')->insert($ofLeaver = mcpRow(2, ['user_id' => $leaver]));
    $db->table('mcp_grants')->insert($stopped = mcpRow(2, ['revoked_at' => now(), 'revoked_by_id' => $stopper]));
    $left = fn (): array => $db->table('mcp_grants')->orderBy('id')->pluck('ulid')->all();

    $db->table('sites')->where('id', 1)->delete();
    expect($left())->toBe([$ofClient['ulid'], $ofLeaver['ulid'], $stopped['ulid']]);

    $token = mcpTokens($client, $leaver, now()->addHour());
    Passport::authCode()->forceFill(['id' => mcpTokenId(), 'user_id' => $leaver, 'client_id' => $client->id, 'scopes' => '[]', 'revoked' => false, 'expires_at' => now()->addMinutes(10)])->save();
    $db->table('oauth_clients')->where('id', $client->id)->delete();
    expect($left())->toBe([$ofLeaver['ulid'], $stopped['ulid']])
        ->and(Token::query()->whereKey($token->id)->exists())->toBeFalse()
        ->and(RefreshToken::query()->count())->toBe(0)
        ->and(AuthCode::query()->count())->toBe(0);

    mcpTokens(mcpClient(), $leaver, now()->addHour());
    $db->table('users')->where('id', $leaver)->delete();
    $db->table('users')->where('id', $stopper)->delete();
    expect($left())->toBe([$stopped['ulid']])
        ->and(Token::query()->count())->toBe(0)
        ->and(RefreshToken::query()->count())->toBe(0)
        ->and((array) $db->table('mcp_grants')->first(['site_id', 'revoked_by_id']))->toBe(['site_id' => 2, 'revoked_by_id' => null])
        ->and($db->table('mcp_grants')->value('revoked_at'))->not->toBeNull();
});

it('reads and writes the scopes as a list, each once and in order, and mass-assigns only who, what and how far', function (): void {
    $values = ['user_id' => mcpUser(), 'oauth_client_id' => mcpClient()->id, 'scopes' => ['mcp:redirects', 'mcp:read', 'mcp:read']];

    $grant = app(Tenancy::class)->enter(1, function () use ($values): McpGrant {
        McpGrant::query()->create($values);
        $grant = McpGrant::query()->firstOrFail();
        expect($grant->scopes)->toBe(['mcp:read', 'mcp:redirects'])
            ->and($grant->toArray()['scopes'])->toBe(['mcp:read', 'mcp:redirects']);

        $grant->scopes = ['mcp:import'];
        $grant->last_used_at = now();
        $grant->save();

        return McpGrant::query()->firstOrFail();
    });
    expect($grant->scopes)->toBe(['mcp:import'])
        ->and($grant->last_used_at?->isToday())->toBeTrue()
        ->and($grant->revoked_at)->toBeNull();

    // refused before it could be read as part of the array's own syntax
    foreach (['mcp:use', 'mcp:read,mcp:import', '}'] as $word) {
        expect(fn () => new McpGrant(['scopes' => [$word]]))->toThrow(InvalidArgumentException::class);
    }

    foreach (['id' => 9, 'site_id' => 2, 'ulid' => 'X', 'revoked_at' => now(), 'revoked_by_id' => 1, 'last_used_at' => now()] as $key => $value) {
        try {
            $filled = (new McpGrant([$key => $value]))->getAttributes();
        } catch (MassAssignmentException) {
            $filled = [];
        }
        expect($filled)->toBe([], $key);
    }
});

it('works with Passport\'s own classes as the app role, from the application to the last revoked token', function (): void {
    $clients = app(ClientRepository::class);
    $user = mcpUser();

    $client = $clients->createAuthorizationCodeGrantClient('Claude Code', ['http://localhost:3118/callback'], confidential: false);
    $found = $clients->findActive($client->id);
    expect(Str::isUuid($client->id))->toBeTrue()
        ->and($found?->redirect_uris)->toBe(['http://localhost:3118/callback'])
        ->and($found?->grant_types)->toBe(['authorization_code', 'refresh_token'])
        ->and($found?->confidential())->toBeFalse();

    // a confidential one: its secret is stored as a hash only
    $confidential = $clients->createAuthorizationCodeGrantClient('Server', ['https://example.test/cb']);
    $stored = DB::table('oauth_clients')->where('id', $confidential->id)->first();
    expect(Hash::check((string) $confidential->plainSecret, $stored->secret))->toBeTrue()
        ->and($stored->secret)->not->toContain((string) $confidential->plainSecret);

    $entity = app(ClientEntityRepository::class)->getClientEntity($client->id);
    $ends = now()->addHour()->startOfSecond()->toDateTimeImmutable();

    $code = new AuthCodeEntity;
    $code->setIdentifier(mcpTokenId());
    $code->setClient($entity);
    $code->setUserIdentifier((string) $user);
    $code->addScope(new Scope('mcp:read'));
    $code->setExpiryDateTime($ends);
    $codes = app(AuthCodeRepository::class);
    $codes->persistNewAuthCode($code);
    expect($codes->isAuthCodeRevoked($code->getIdentifier()))->toBeFalse();
    $codes->revokeAuthCode($code->getIdentifier());
    expect($codes->isAuthCodeRevoked($code->getIdentifier()))->toBeTrue()
        ->and(AuthCode::query()->findOrFail($code->getIdentifier())->expires_at->getTimestamp())->toBe($ends->getTimestamp());

    $access = new AccessTokenEntity((string) $user, [new Scope('mcp:read'), new Scope('mcp:import')], $entity);
    $access->setIdentifier(mcpTokenId());
    $access->setExpiryDateTime($ends);
    $accessTokens = app(AccessTokenRepository::class);
    $accessTokens->persistNewAccessToken($access);

    $refresh = new RefreshTokenEntity;
    $refresh->setIdentifier(mcpTokenId());
    $refresh->setAccessToken($access);
    $refresh->setExpiryDateTime($ends);
    $refreshTokens = app(RefreshTokenRepository::class);
    $refreshTokens->persistNewRefreshToken($refresh);

    $token = Token::query()->with(['client', 'refreshToken'])->findOrFail($access->getIdentifier());
    expect($token->scopes)->toBe(['mcp:read', 'mcp:import'])
        ->and($token->can('mcp:redirects'))->toBeFalse()
        ->and($token->user_id)->toBe($user)
        ->and($token->client->id)->toBe($client->id)
        ->and($token->refreshToken?->id)->toBe($refresh->getIdentifier())
        ->and($token->expires_at->getTimestamp())->toBe($ends->getTimestamp())
        ->and($accessTokens->isAccessTokenRevoked($access->getIdentifier()))->toBeFalse()
        ->and($refreshTokens->isRefreshTokenRevoked($refresh->getIdentifier()))->toBeFalse();

    // one use of a refresh token revokes it and its access token
    $accessTokens->revokeAccessToken($access->getIdentifier());
    $refreshTokens->revokeRefreshToken($refresh->getIdentifier());
    expect($accessTokens->isAccessTokenRevoked($access->getIdentifier()))->toBeTrue()
        ->and($refreshTokens->isRefreshTokenRevoked($refresh->getIdentifier()))->toBeTrue();

    // closing the application revokes what is left of it and keeps the row
    $left = mcpTokens($client, $user, now()->addHour());
    $clients->delete($client);
    expect($left->fresh()?->revoked)->toBeTrue()
        ->and($left->refreshToken()->first()?->revoked)->toBeTrue()
        // a repository remembers the application it found (once()), so ask the table and a new one
        ->and(Client::query()->findOrFail($client->id)->revoked)->toBeTrue()
        ->and(app()->build(ClientEntityRepository::class)->getClientEntity($client->id))->toBeNull();
});

it('refuses the app role a changed owner, reach or end of a token, and deleting an application', function (string $table, array $change): void {
    $client = mcpClient();
    $user = mcpUser();
    mcpTokens($client, $user, now()->addHour());
    Passport::authCode()->forceFill(['id' => mcpTokenId(), 'user_id' => $user, 'client_id' => $client->id, 'scopes' => '[]', 'revoked' => false, 'expires_at' => now()->addMinutes(10)])->save();

    expect(fn () => $change === [] ? DB::table($table)->delete() : DB::table($table)->update($change))
        ->toThrow(QueryException::class, "permission denied for table {$table}");
})->with([
    'a token of another user' => ['oauth_access_tokens', ['user_id' => 1]],
    'a token with more scopes' => ['oauth_access_tokens', ['scopes' => '["*"]']],
    'a longer access token' => ['oauth_access_tokens', ['expires_at' => '2099-01-01']],
    'a longer refresh token' => ['oauth_refresh_tokens', ['expires_at' => '2099-01-01']],
    'a code of another user' => ['oauth_auth_codes', ['user_id' => 1]],
    'an application with more ways to ask' => ['oauth_clients', ['grant_types' => '["client_credentials"]']],
    'an application with another return address' => ['oauth_clients', ['redirect_uris' => '["https://example.test/other"]']],
    'an application with another secret' => ['oauth_clients', ['secret' => 'x']],
    'an application with another name' => ['oauth_clients', ['name' => 'x']],
    'an application deleted' => ['oauth_clients', []],
]);

it('refuses a code or a token without an end', function (): void {
    $client = mcpClient();
    $user = mcpUser();

    foreach ([
        Passport::authCode()->forceFill(['id' => mcpTokenId(), 'user_id' => $user, 'client_id' => $client->id, 'revoked' => false]),
        Passport::token()->forceFill(['id' => mcpTokenId(), 'client_id' => $client->id, 'revoked' => false]),
        Passport::refreshToken()->forceFill(['id' => mcpTokenId(), 'access_token_id' => mcpTokens($client, $user, now()->addHour())->id, 'revoked' => false]),
    ] as $endless) {
        expect(fn () => $endless->save())->toThrow(QueryException::class, 'null value in column "expires_at"');
    }
});

it('lets Passport\'s purge remove what ended over a week ago, as the app role', function (): void {
    $client = mcpClient();
    $user = mcpUser();
    mcpTokens($client, $user, now()->subDays(8));
    $recent = mcpTokens($client, $user, now()->subDay());
    $live = mcpTokens($client, $user, now()->addHour());
    foreach ([now()->subDays(8), now()->addMinutes(10)] as $ends) {
        Passport::authCode()->forceFill(['id' => mcpTokenId(), 'user_id' => $user, 'client_id' => $client->id, 'scopes' => '[]', 'revoked' => false, 'expires_at' => $ends])->save();
    }

    app(Kernel::class)->registerCommand(new PurgeCommand);
    $devices = Passport::$deviceCodeGrantEnabled;
    Passport::$deviceCodeGrantEnabled = false;    // no device-code table: that sign-in is not offered
    try {
        $this->artisan('passport:purge', ['--expired' => true])->assertSuccessful();
    } finally {
        Passport::$deviceCodeGrantEnabled = $devices;
    }

    expect(Token::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $live->id])
        ->and(RefreshToken::query()->pluck('access_token_id')->all())->toEqualCanonicalizing([$recent->id, $live->id])
        ->and(AuthCode::query()->count())->toBe(1)
        ->and(Client::query()->count())->toBe(1);
});

it('has an index for each clean-up and list query', function (string $sql, array $bindings, string $index): void {
    $db = DB::connection('pgsql_admin');
    $plan = $db->transaction(function () use ($db, $sql, $bindings): string {
        $db->statement('set local enable_seqscan = off');    // a handful of rows: ask which index fits, not what is cheapest

        return collect($db->select("explain {$sql}", $bindings))->map(fn ($r): string => array_values((array) $r)[0])->implode("\n");
    });

    expect($plan)->toContain($index);
})->with([
    'ended access tokens' => ['select id from oauth_access_tokens where expires_at < ?', ['2026-01-01'], 'oauth_access_tokens_expires_at_index'],
    'ended refresh tokens' => ['select id from oauth_refresh_tokens where expires_at < ?', ['2026-01-01'], 'oauth_refresh_tokens_expires_at_index'],
    'ended codes' => ['select id from oauth_auth_codes where expires_at < ?', ['2026-01-01'], 'oauth_auth_codes_expires_at_index'],
    'old applications' => ['select id from oauth_clients where created_at < ?', ['2026-01-01'], 'oauth_clients_created_at_index'],
    'a refresh token by its access token' => ['select id from oauth_refresh_tokens where access_token_id = ?', ['x'], 'oauth_refresh_tokens_access_token_id_index'],
    'a website\'s connections, newest first' => ['select id from mcp_grants where site_id = ? order by created_at desc, id desc limit 20', [1], 'mcp_grants_site_id_created_at_id_index'],
]);

it('opens no address of Passport or of the MCP package', function (): void {
    expect(app()->getLoadedProviders())->not->toHaveKey(PassportServiceProvider::class);

    $opened = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $address = ltrim($route->uri(), '/');
        $name = (string) $route->getName();
        $ours = str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\');
        // the addresses of App\Modules\Mcp: their names, actions, host and middleware are read in RoutesTest
        if (($ours && str_starts_with($name, 'mcp.')) || $address === 'mcp/sites/{ulid}') {
            continue;
        }
        // /oauth/… and oauth.… are the website's own sign-in with Google, Facebook… (App controllers only)
        if (preg_match('~^(passport|mcp|\.well-known/(oauth|openid))~', $address) === 1
            || preg_match('~^(passport|mcp)\b~', $name) === 1
            || preg_match('~^\\\\?Laravel\\\\(Passport|Mcp)\\\\~', $route->getActionName()) === 1
            || preg_grep('~^\\\\?Laravel\\\\(Passport|Mcp)\\\\~', array_filter($route->gatherMiddleware(), is_string(...))) !== []
            || ((str_starts_with($address, 'oauth') || str_starts_with($name, 'oauth')) && ! $ours)) {
            $opened[] = implode(' ', [...$route->methods(), $address, $name, $route->getActionName()]);
        }
    }

    expect($opened)->toBe([])
        ->and(base_path('routes/ai.php'))->not->toBeFile()    // the MCP package loads it by itself
        ->and(Route::has('oauth.callback'))->toBeTrue();    // the list was read
});

it('keeps Passport\'s own migrations out: not published, not run', function (): void {
    $files = array_map(basename(...), glob(database_path('migrations/*oauth*')) ?: []);
    $paths = array_filter(app('migrator')->paths(), fn (string $path): bool => str_contains($path, 'passport'));

    expect($files)->toBe([basename(MCP_OAUTH_MIGRATION)])
        ->and($paths)->toBe([])
        ->and(DB::connection('pgsql_admin')->table('migrations')->where('migration', 'like', '%oauth%')->pluck('migration')->all())->toBe([basename(MCP_OAUTH_MIGRATION, '.php')])
        ->and(DB::connection('pgsql_admin')->scalar("select to_regclass('public.oauth_device_codes')"))->toBeNull();
});
